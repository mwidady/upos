<?php

namespace app\components;

use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;

class StationDataReset
{
    const ALL = 'all';
    const INVOICES = 'invoices';
    const STOCK = 'stock';
    const ITEMS = 'items';
    const EXPENSES = 'expenses';

    private $db;

    public function __construct(Connection $db)
    {
        $this->db = $db;
    }

    public static function options()
    {
        return [
            self::ALL => 'All data (items, invoices, expenses and stock)',
            self::INVOICES => 'Invoices only',
            self::STOCK => 'Stock only',
            self::ITEMS => 'Items, stock and invoices',
            self::EXPENSES => 'Expenses only',
        ];
    }

    public static function labels()
    {
        return [
            'items' => 'Items',
            'invoices' => 'Invoices',
            'transactions' => 'Sale lines / pending sales',
            'payment_transactions' => 'Invoice payments',
            'quantity' => 'Stock entry logs',
            'quantity_total' => 'Stock totals',
            'expenditures' => 'Expenses',
        ];
    }

    public function preview($stationId, $type)
    {
        $this->validateType($type);
        $branches = $this->branchIds($stationId, false);
        return $this->counts($branches, $type);
    }

    public function reset($stationId, $type, array $expectedCounts, callable $audit)
    {
        $this->validateType($type);

        return $this->db->transaction(function () use ($stationId, $type, $expectedCounts, $audit) {
            $branches = $this->branchIds($stationId, true);
            $items = $this->ids('items', $branches);
            $invoices = $this->ids('invoices', $branches);
            $removeItems = in_array($type, [self::ALL, self::ITEMS], true);
            $removeInvoices = in_array($type, [self::ALL, self::ITEMS, self::INVOICES], true);
            $resetStock = $removeItems || $type === self::STOCK;
            $removeExpenses = in_array($type, [self::ALL, self::EXPENSES], true);

            if ($removeItems || $resetStock) {
                $this->lockRows((new Query())->select('id')->from('items')->where(['branch_id' => $branches]));
            }
            if ($removeInvoices) {
                $this->lockRows((new Query())->select('id')->from('invoices')->where(['branch_id' => $branches]));
            }
            if ($removeExpenses) {
                $this->lockRows((new Query())->select('id')->from('expenditures')->where(['branch_id' => $branches]));
            }

            // An item must not cascade into an invoice belonging to another station.
            if ($removeItems) {
                $crossStation = (new Query())->from('transactions t')
                    ->where(['t.item_id' => $items])
                    ->andWhere(['not', ['t.invoice_id' => null]])
                    ->andWhere(['not in', 't.invoice_id', $invoices])
                    ->exists($this->db);
                if ($crossStation) {
                    throw new \DomainException('An item is linked to an invoice outside this station. Resolve the cross-station link first.');
                }
            }

            $counts = $this->counts($branches, $type);
            if ($counts !== $expectedCounts) {
                throw new \DomainException('The affected record counts changed. Review the new preview before resetting.');
            }

            if ($removeInvoices) {
                $this->db->createCommand()->delete('payment_transactions', ['invoice_id' => $invoices])->execute();
            }
            if ($removeInvoices || $removeItems) {
                $condition = $removeItems
                    ? ['or', ['invoice_id' => $invoices], ['item_id' => $items]]
                    : ['invoice_id' => $invoices];
                $this->db->createCommand()->delete('transactions', $condition)->execute();
            }
            if ($removeInvoices) {
                $this->db->createCommand()->delete('invoices', ['branch_id' => $branches])->execute();
            }
            if ($resetStock) {
                $this->db->createCommand()->delete('quantity', ['item_id' => $items])->execute();
                if ($removeItems) {
                    $this->db->createCommand()->delete('quantity_total', ['item_id' => $items])->execute();
                } else {
                    $this->db->createCommand()->update('quantity_total', [
                        'quantity_t' => 0,
                        'last_update' => new Expression('CURRENT_TIMESTAMP'),
                    ], ['item_id' => $items])->execute();
                }
            }
            if ($removeItems) {
                $this->db->createCommand()->delete('items', ['branch_id' => $branches])->execute();
            }
            if ($removeExpenses) {
                $this->db->createCommand()->delete('expenditures', ['branch_id' => $branches])->execute();
            }

            $audit($counts);
            return $counts;
        });
    }

    private function validateType($type)
    {
        if (!is_string($type) || !isset(self::options()[$type])) {
            throw new \DomainException('Please select a valid reset type.');
        }
    }

    private function branchIds($stationId, $lock)
    {
        if (!is_scalar($stationId) || !ctype_digit((string) $stationId) || (int) $stationId < 1) {
            throw new \DomainException('Please select a valid station.');
        }
        $station = (new Query())->select('id')->from('stations')->where(['id' => (int) $stationId]);
        $branches = (new Query())->select('id')->from('branch')->where(['station_id' => (int) $stationId])->orderBy('id');
        if ($lock) {
            $stationIds = $this->lockRows($station);
            $ids = $this->lockRows($branches);
        } else {
            $stationIds = $station->column($this->db);
            $ids = $branches->column($this->db);
        }
        if (!$stationIds || !$ids) {
            throw new \DomainException('The station does not exist or has no branches.');
        }
        return $ids;
    }

    private function lockRows(Query $query)
    {
        $command = $query->createCommand($this->db);
        if (in_array($this->db->driverName, ['mysql', 'pgsql'], true)) {
            $command = $this->db->createCommand($command->sql . ' FOR UPDATE', $command->params);
        }
        return $command->queryColumn();
    }

    private function ids($table, array $branches)
    {
        return (new Query())->select('id')->from($table)->where(['branch_id' => $branches]);
    }

    private function counts(array $branches, $type)
    {
        $items = $this->ids('items', $branches);
        $invoices = $this->ids('invoices', $branches);
        $removeItems = in_array($type, [self::ALL, self::ITEMS], true);
        $removeInvoices = in_array($type, [self::ALL, self::ITEMS, self::INVOICES], true);
        $counts = [];

        if ($removeItems) {
            $counts['items'] = (int) (new Query())->from('items')->where(['branch_id' => $branches])->count('*', $this->db);
        }
        if ($removeInvoices) {
            $counts['invoices'] = (int) (new Query())->from('invoices')->where(['branch_id' => $branches])->count('*', $this->db);
            $condition = $removeItems
                ? ['or', ['invoice_id' => $invoices], ['item_id' => $items]]
                : ['invoice_id' => $invoices];
            $counts['transactions'] = (int) (new Query())->from('transactions')->where($condition)->count('*', $this->db);
            $counts['payment_transactions'] = (int) (new Query())->from('payment_transactions')
                ->where(['invoice_id' => $invoices])->count('*', $this->db);
        }
        if ($removeItems || $type === self::STOCK) {
            foreach (['quantity', 'quantity_total'] as $table) {
                $counts[$table] = (int) (new Query())->from($table)->where(['item_id' => $items])->count('*', $this->db);
            }
        }
        if (in_array($type, [self::ALL, self::EXPENSES], true)) {
            $counts['expenditures'] = (int) (new Query())->from('expenditures')
                ->where(['branch_id' => $branches])->count('*', $this->db);
        }
        return $counts;
    }
}
