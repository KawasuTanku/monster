<?php

declare(strict_types=1);

namespace Monster;

/**
 * Cash view of the business: where the money is and how it moved.
 *
 * Profit & loss (TransactionRepository::summary) answers "did I make money?".
 * CashBook answers "how much money do I have, and where?". The two differ:
 *   - a sale on a tab is revenue now but cash only when the customer pays,
 *   - transfers between accounts and the owner's own money in/out move cash
 *     but are not income or expenses,
 *   - a cash count can correct a balance that drifted from reality.
 *
 * Money movements that feed a balance:
 *   transactions   sale (+) / expense (-) tagged with accountId; tab charges
 *                  (customerId set) never move cash and carry no account
 *   tab_payments   + into accountId
 *   cash_entries   transfers, owner in/out, count adjustments (CashEntry)
 */
final class CashBook
{
    public function __construct(
        private AccountRepository $accounts,
        private TransactionRepository $txns,
        private TabPaymentRepository $payments,
        private CashEntryRepository $entries,
    ) {}

    /**
     * Every movement affecting one account, oldest first, with a running
     * balance. Movements dated before the account's openingDate are skipped.
     * Pass $asOf (YYYY-MM-DD) to stop after that day.
     *
     * @return list<array{date: string, createdAt: int, kind: string, label: string, note: string, amount: float, balance: float, ref: string}>
     */
    public function ledger(Account $account, ?string $asOf = null): array
    {
        $rows = [];
        foreach ($this->txns->all() as $t) {
            if ($t->accountId !== $account->id || $t->customerId !== '') {
                continue;
            }
            $isSale = $t->type === Transaction::TYPE_SALE;
            $rows[] = [
                'date' => $t->date, 'createdAt' => $t->createdAt,
                'kind' => $t->type, 'label' => $isSale ? 'Sale' : 'Expense',
                'note' => trim($t->category . ($t->note !== '' ? ' · ' . $t->note : ''), ' ·'),
                'amount' => $isSale ? $t->amount : -$t->amount, 'ref' => 'txn:' . $t->id,
            ];
        }
        foreach ($this->payments->all() as $p) {
            if ($p->accountId !== $account->id) {
                continue;
            }
            $rows[] = [
                'date' => $p->date, 'createdAt' => $p->createdAt,
                'kind' => 'tab_payment', 'label' => 'Tab payment', 'note' => $p->note,
                'amount' => $p->amount, 'ref' => 'pay:' . $p->customerId,
            ];
        }
        $names = $this->accountNames();
        foreach ($this->entries->all() as $c) {
            $effect = $c->effectOn($account->id);
            $touches = $c->accountId === $account->id || $c->toAccountId === $account->id;
            if (!$touches) {
                continue;
            }
            $label = $c->label();
            if ($c->kind === CashEntry::KIND_TRANSFER) {
                $label = $c->toAccountId === $account->id
                    ? 'Transfer from ' . ($names[$c->accountId] ?? '?')
                    : 'Transfer to ' . ($names[$c->toAccountId] ?? '?');
            } elseif ($c->kind === CashEntry::KIND_COUNT) {
                $label = 'Count: $' . money((float) $c->counted)
                    . (abs($c->amount) < 0.005 ? ' (matched)' : ' (' . ($c->amount > 0 ? 'over' : 'short') . ' $' . money(abs($c->amount)) . ')');
            }
            $rows[] = [
                'date' => $c->date, 'createdAt' => $c->createdAt,
                'kind' => $c->kind, 'label' => $label, 'note' => $c->note,
                'amount' => $effect, 'ref' => 'cash:' . $c->id,
            ];
        }

        $rows = array_values(array_filter($rows, static fn(array $r): bool =>
            $account->counts($r['date']) && ($asOf === null || $r['date'] <= $asOf)));
        usort($rows, static fn(array $a, array $b): int =>
            $a['date'] <=> $b['date'] ?: $a['createdAt'] <=> $b['createdAt']);

        $bal = $account->openingBalance;
        foreach ($rows as &$r) {
            $bal += $r['amount'];
            $r['amount'] = round($r['amount'], 2);
            $r['balance'] = round($bal, 2);
        }
        unset($r);
        return $rows;
    }

    /** Balance of one account, optionally as of the end of a given day. */
    public function balance(Account $account, ?string $asOf = null): float
    {
        $bal = $account->openingBalance;
        foreach ($this->ledger($account, $asOf) as $r) {
            $bal += $r['amount'];
        }
        return round($bal, 2);
    }

    /**
     * Current balance of every account, archived ones included when they still
     * hold money, plus the most recent count for each.
     *
     * @return list<array{account: Account, balance: float, lastCount: ?CashEntry}>
     */
    public function balances(): array
    {
        $lastCount = [];
        foreach ($this->entries->all() as $c) { // newest first
            if ($c->kind === CashEntry::KIND_COUNT && !isset($lastCount[$c->accountId])) {
                $lastCount[$c->accountId] = $c;
            }
        }
        $out = [];
        foreach ($this->accounts->all() as $a) {
            $bal = $this->balance($a);
            if ($a->archived && abs($bal) < 0.005) {
                continue;
            }
            $out[] = ['account' => $a, 'balance' => $bal, 'lastCount' => $lastCount[$a->id] ?? null];
        }
        return $out;
    }

    /** Sum of all account balances. */
    public function totalCash(): float
    {
        return round(array_sum(array_column($this->balances(), 'balance')), 2);
    }

    /**
     * Sales, expenses and tab payments with no account. They are left out of
     * every balance (typically entries from before accounts existed).
     */
    public function unassignedCount(): int
    {
        $n = 0;
        foreach ($this->txns->all() as $t) {
            if ($t->accountId === '' && $t->customerId === '') {
                $n++;
            }
        }
        foreach ($this->payments->all() as $p) {
            if ($p->accountId === '') {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Month-by-month cash flow, on a cash basis: money that actually came in or
     * went out, whatever account it used (untagged entries included). Tab
     * charges count when they are paid, not when they are made. Transfers move
     * money between accounts and cancel out, so they are not listed.
     *
     * @param array{from?: string, to?: string} $filters
     * @return array{months: list<array<string, mixed>>, totals: array<string, float>}
     */
    public function cashFlow(array $filters = []): array
    {
        $from = trim($filters['from'] ?? '');
        $to = trim($filters['to'] ?? '');
        $inRange = static fn(string $d): bool => ($from === '' || $d >= $from) && ($to === '' || $d <= $to);
        $fields = ['sales', 'tabPayments', 'ownerIn', 'expenses', 'ownerOut', 'adjustments'];
        $blank = array_fill_keys($fields, 0.0);
        $buckets = [];
        $add = static function (string $date, string $field, float $amount) use (&$buckets, $blank, $inRange): void {
            if (!$inRange($date)) {
                return;
            }
            $p = substr($date, 0, 7);
            $buckets[$p] ??= $blank;
            $buckets[$p][$field] += $amount;
        };

        foreach ($this->txns->all() as $t) {
            if ($t->customerId !== '') {
                continue; // tab charge: no cash until it is paid
            }
            $add($t->date, $t->type === Transaction::TYPE_EXPENSE ? 'expenses' : 'sales', $t->amount);
        }
        foreach ($this->payments->all() as $p) {
            $add($p->date, 'tabPayments', $p->amount);
        }
        foreach ($this->entries->all() as $c) {
            match ($c->kind) {
                CashEntry::KIND_OWNER_IN => $add($c->date, 'ownerIn', $c->amount),
                CashEntry::KIND_OWNER_OUT => $add($c->date, 'ownerOut', $c->amount),
                CashEntry::KIND_COUNT => $add($c->date, 'adjustments', $c->amount),
                default => null,
            };
        }
        ksort($buckets);

        $months = [];
        $totals = $blank + ['moneyIn' => 0.0, 'moneyOut' => 0.0, 'net' => 0.0];
        foreach ($buckets as $period => $b) {
            $in = $b['sales'] + $b['tabPayments'] + $b['ownerIn'];
            $out = $b['expenses'] + $b['ownerOut'];
            $row = array_map(static fn(float $v): float => round($v, 2), $b);
            $row['moneyIn'] = round($in, 2);
            $row['moneyOut'] = round($out, 2);
            $row['net'] = round($in - $out + $b['adjustments'], 2);
            foreach ($row as $k => $v) {
                $totals[$k] += $v;
            }
            $ts = strtotime($period . '-01');
            $months[] = ['period' => $period, 'label' => $ts !== false ? date('M Y', $ts) : $period] + $row;
        }
        return ['months' => $months, 'totals' => array_map(static fn(float $v): float => round($v, 2), $totals)];
    }

    /** @return array<string, string> account id => name */
    private function accountNames(): array
    {
        $out = [];
        foreach ($this->accounts->all() as $a) {
            $out[$a->id] = $a->name;
        }
        return $out;
    }
}
