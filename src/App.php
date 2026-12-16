<?php

declare(strict_types=1);

namespace Monster;

/**
 * Application wiring. Centralizes config resolution so the front controller and
 * CLI setup share the same paths. Data lives in data/db.sqlite next to web/ so it
 * is NOT web-served (outside the document root). A legacy db.json is imported
 * automatically on first boot (see Storage).
 */
final class App
{
    public Storage $storage;
    public Auth $auth;
    public TransactionRepository $txns;
    public InventoryRepository $inv;
    public CustomerRepository $customers;
    public TabPaymentRepository $tabs;
    public AccountRepository $accounts;
    public CashEntryRepository $cashEntries;
    public CashBook $cash;
    public Categories $categories;
    public Restock $restock;
    public Stock $stock;
    public Backup $backup;

    public function __construct(string $baseDir)
    {
        $dataDir = rtrim($baseDir, '/') . '/data';
        if (!is_dir($dataDir)) {
            @mkdir($dataDir, 0o750, true);
        }
        $this->storage = new Storage($dataDir . '/db.sqlite');
        $this->auth = new Auth($this->storage);
        $this->txns = new TransactionRepository($this->storage);
        $this->inv = new InventoryRepository($this->storage);
        $this->customers = new CustomerRepository($this->storage);
        $this->tabs = new TabPaymentRepository($this->storage);
        $this->accounts = new AccountRepository($this->storage);
        $this->cashEntries = new CashEntryRepository($this->storage);
        $this->cash = new CashBook($this->accounts, $this->txns, $this->tabs, $this->cashEntries);
        $this->categories = new Categories($this->storage, $this->txns);
        $this->restock = new Restock($this->storage, $this->inv, $this->txns);
        $this->stock = new Stock($this->inv);
        $this->backup = new Backup($this->storage);
    }
}
