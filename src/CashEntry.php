<?php

declare(strict_types=1);

namespace Monster;

/**
 * A money movement that is NOT income or an expense, so it never touches the
 * profit & loss figures:
 *
 *   transfer   money moved between two accounts (accountId -> toAccountId)
 *   owner_in   the owner puts their own money into the business (into accountId)
 *   owner_out  the owner takes money out for themselves (from accountId)
 *   count      a cash count / statement check of accountId. `counted` is the
 *              real amount found and `amount` is the signed difference from
 *              what the app expected (counted - expected), which is applied to
 *              the balance so it matches reality from then on.
 *
 * amount is positive for every kind except count, where it is signed.
 */
final class CashEntry
{
    public const KIND_TRANSFER = 'transfer';
    public const KIND_OWNER_IN = 'owner_in';
    public const KIND_OWNER_OUT = 'owner_out';
    public const KIND_COUNT = 'count';
    public const LABELS = [
        self::KIND_TRANSFER => 'Transfer',
        self::KIND_OWNER_IN => 'Owner money in',
        self::KIND_OWNER_OUT => 'Owner draw',
        self::KIND_COUNT => 'Count',
    ];

    public string $id = '';
    public string $kind = '';
    public string $accountId = '';
    /** Destination account for transfers, '' otherwise. */
    public string $toAccountId = '';
    public float $amount = 0.0;
    /** For counts: the amount actually counted. Null for every other kind. */
    public ?float $counted = null;
    public string $date = '';
    public string $note = '';
    public int $createdAt = 0;

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        $c = new self();
        $c->id = (string) ($row['id'] ?? '');
        $c->kind = (string) ($row['kind'] ?? '');
        $c->accountId = (string) ($row['accountId'] ?? '');
        $c->toAccountId = (string) ($row['toAccountId'] ?? '');
        $c->amount = (float) ($row['amount'] ?? 0);
        $c->counted = isset($row['counted']) && $row['counted'] !== '' ? (float) $row['counted'] : null;
        $c->date = (string) ($row['date'] ?? date('Y-m-d'));
        $c->note = (string) ($row['note'] ?? '');
        $c->createdAt = (int) ($row['createdAt'] ?? time());
        return $c;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'accountId' => $this->accountId,
            'toAccountId' => $this->toAccountId,
            'amount' => round($this->amount, 2),
            'counted' => $this->counted === null ? null : round($this->counted, 2),
            'date' => $this->date,
            'note' => $this->note,
            'createdAt' => $this->createdAt,
        ];
    }

    public function label(): string
    {
        return self::LABELS[$this->kind] ?? $this->kind;
    }

    /**
     * Signed effect of this entry on one account's balance.
     */
    public function effectOn(string $accountId): float
    {
        return match ($this->kind) {
            self::KIND_TRANSFER => ($this->toAccountId === $accountId ? $this->amount : 0.0)
                - ($this->accountId === $accountId ? $this->amount : 0.0),
            self::KIND_OWNER_IN => $this->accountId === $accountId ? $this->amount : 0.0,
            self::KIND_OWNER_OUT => $this->accountId === $accountId ? -$this->amount : 0.0,
            self::KIND_COUNT => $this->accountId === $accountId ? $this->amount : 0.0,
            default => 0.0,
        };
    }
}
