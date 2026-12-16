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
        $owed = $account->isOwed();
        foreach ($this->txns->all() as $t) {
            if ($t->accountId !== $account->id || $t->customerId !== '') {
                continue;
            }
            $isSale = $t->type === Transaction::TYPE_SALE;
            $label = $isSale ? 'Sale' : 'Expense';
            if ($owed) {
                $label = $isSale ? 'Sale money kept by you' : 'Paid by you';
            }
            $rows[] = [
                'date' => $t->date, 'createdAt' => $t->createdAt,
                'kind' => $t->type, 'label' => $label,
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
                'kind' => 'tab_payment', 'label' => $owed ? 'Tab payment kept by you' : 'Tab payment', 'note' => $p->note,
                'amount' => $p->amount, 'ref' => 'pay:' . $p->customerId,
            ];
        }
        $names = $this->accountNames();
        $map = $this->accounts->map();
        foreach ($this->entries->all() as $c) {
            $effect = $c->effectOn($account->id);
            $touches = $c->accountId === $account->id || $c->toAccountId === $account->id;
            if (!$touches) {
                continue;
            }
            $label = $c->label();
            if ($c->kind === CashEntry::KIND_TRANSFER) {
                $incoming = $c->toAccountId === $account->id;
                $other = $incoming ? $c->accountId : $c->toAccountId;
                $otherOwed = ($map[$other] ?? null)?->isOwed() ?? false;
                $label = match (true) {
                    $owed && $incoming => 'Repaid you from ' . ($names[$other] ?? '?'),
                    $owed => 'Loan to ' . ($names[$other] ?? '?'),
                    $otherOwed && $incoming => 'Loan from you',
                    $otherOwed => 'Repaid you',
                    $incoming => 'Transfer from ' . ($names[$other] ?? '?'),
                    default => 'Transfer to ' . ($names[$other] ?? '?'),
                };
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

    /** Sum of the real money accounts' balances ("Owed to owner" excluded). */
    public function totalCash(): float
    {
        $total = 0.0;
        foreach ($this->balances() as $b) {
            if (!$b['account']->isOwed()) {
                $total += $b['balance'];
            }
        }
        return round($total, 2);
    }

    /**
     * What the business owes the owner across "Owed to owner" accounts, as a
     * positive number (negative if the owner has been repaid more than lent).
     */
    public function owedToOwner(): float
    {
        $owed = 0.0;
        foreach ($this->balances() as $b) {
            if ($b['account']->isOwed()) {
                $owed -= $b['balance'];
            }
        }
        return round($owed, 2);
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
     * "Owed to owner" accounts are the owner's money, not the business's:
     * spending from one is an expense paid for with a loan from the owner
     * (ownerIn), money landing in one (sales kept, repayments) is paid out to
     * the owner (ownerOut). So ownerIn / ownerOut cover both contributions and
     * draws and loans and repayments.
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

        $owedIds = [];
        foreach ($this->accounts->all() as $a) {
            if ($a->isOwed()) {
                $owedIds[$a->id] = true;
            }
        }
        foreach ($this->txns->all() as $t) {
            if ($t->customerId !== '') {
                continue; // tab charge: no cash until it is paid
            }
            $isExpense = $t->type === Transaction::TYPE_EXPENSE;
            $add($t->date, $isExpense ? 'expenses' : 'sales', $t->amount);
            if (isset($owedIds[$t->accountId])) {
                $add($t->date, $isExpense ? 'ownerIn' : 'ownerOut', $t->amount);
            }
        }
        foreach ($this->payments->all() as $p) {
            $add($p->date, 'tabPayments', $p->amount);
            if (isset($owedIds[$p->accountId])) {
                $add($p->date, 'ownerOut', $p->amount);
            }
        }
        foreach ($this->entries->all() as $c) {
            if ($c->kind === CashEntry::KIND_TRANSFER) {
                $fromOwed = isset($owedIds[$c->accountId]);
                $toOwed = isset($owedIds[$c->toAccountId]);
                if ($fromOwed && !$toOwed) {
                    $add($c->date, 'ownerIn', $c->amount);   // loan from the owner
                } elseif ($toOwed && !$fromOwed) {
                    $add($c->date, 'ownerOut', $c->amount);  // owner repaid
                }
                continue;
            }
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
