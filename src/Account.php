<?php

declare(strict_types=1);

namespace Monster;

/**
 * A place where the business keeps money: the cash box, a bank account, Venmo…
 *
 * The balance is never stored. It is computed by CashBook from the opening
 * balance plus every money movement tagged with this account that is dated on
 * or after openingDate. Movements dated before openingDate are history that the
 * opening balance already includes, so setting "I have $X as of today" gives a
 * correct balance even when older transactions were never tagged.
 */
final class Account
{
    public const KIND_CASH = 'cash';
    public const KIND_BANK = 'bank';
    public const KIND_APP = 'app';
    /**
     * Money the business owes the owner, e.g. stock bought out of pocket. Not
     * cash: left out of the cash total and never counted. Paying from it
     * pushes the balance below zero; a negative balance is the amount owed,
     * and moving money into it from a real account repays the owner.
     */
    public const KIND_OWED = 'owed';
    public const KINDS = [
        self::KIND_CASH => 'Cash',
        self::KIND_BANK => 'Bank',
        self::KIND_APP => 'Payment app',
        self::KIND_OWED => 'Owed to owner',
    ];

    public string $id = '';
    public string $name = '';
    public string $kind = self::KIND_CASH;
    public float $openingBalance = 0.0;
    /** YYYY-MM-DD. Movements dated before this day are not counted. */
    public string $openingDate = '';
    public bool $archived = false;
    public int $sortOrder = 0;
    public int $createdAt = 0;

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        $a = new self();
        $a->id = (string) ($row['id'] ?? '');
        $a->name = (string) ($row['name'] ?? '');
        $kind = (string) ($row['kind'] ?? self::KIND_CASH);
        $a->kind = array_key_exists($kind, self::KINDS) ? $kind : self::KIND_CASH;
        $a->openingBalance = (float) ($row['openingBalance'] ?? 0);
        $a->openingDate = (string) ($row['openingDate'] ?? '');
        $a->archived = (bool) ($row['archived'] ?? false);
        $a->sortOrder = (int) ($row['sortOrder'] ?? 0);
        $a->createdAt = (int) ($row['createdAt'] ?? time());
        return $a;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->kind,
            'openingBalance' => round($this->openingBalance, 2),
            'openingDate' => $this->openingDate,
            'archived' => $this->archived ? 1 : 0,
            'sortOrder' => $this->sortOrder,
            'createdAt' => $this->createdAt,
        ];
    }

    public function isOwed(): bool
    {
        return $this->kind === self::KIND_OWED;
    }

    /** Does a movement dated $date count towards this account's balance? */
    public function counts(string $date): bool
    {
        return $this->openingDate === '' || $date >= $this->openingDate;
    }
}
