<?php

namespace App\Modules\Tenancy;

use App\Modules\Audit\Audit;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The owner's data export (PRM-6, Q-220; core-tables.md tenants): CSVs of the store's products
 * with stock on hand, customers with khata balances, suppliers with dues, and sale lines and
 * purchase lines for a date range, every branch, paid or unpaid. Amounts in paisa, quantities in
 * base units. Each export is an audit event `export.<dataset>`. Must run inside the owner's tenant
 * transaction (row-level security keeps it to the store).
 */
final class DataExport
{
    public const DATASETS = [
        'products' => 'Products with stock on hand',
        'customers' => 'Customers with khata balances',
        'suppliers' => 'Suppliers with dues',
        'sales' => 'Sales lines (date range)',
        'purchases' => 'Purchase lines (date range)',
    ];

    /** Datasets that need a date range. */
    public const RANGED = ['sales', 'purchases'];

    /** Text cells that start like a spreadsheet formula get a leading apostrophe. */
    private const TEXT = ['product', 'name', 'phone', 'supplier', 'invoice_number', 'receipt_number'];

    public function __construct(private readonly Audit $audit) {}

    /**
     * @param  string|null  $from  Y-m-d, required for sales and purchases
     * @param  string|null  $to  Y-m-d, required for sales and purchases
     *
     * @throws AuthorizationException not the owner
     * @throws InvalidArgumentException an unknown dataset or a missing or reversed range
     */
    public function csv(User $by, string $dataset, ?string $from = null, ?string $to = null): string
    {
        if ($by->role !== 'owner') {
            throw new AuthorizationException('Only the owner can export the store\'s data.');
        }
        if (! array_key_exists($dataset, self::DATASETS)) {
            throw new InvalidArgumentException("Unknown export [{$dataset}].");
        }
        $ranged = in_array($dataset, self::RANGED, true);
        if ($ranged && (! self::isDate($from) || ! self::isDate($to) || $from > $to)) {
            throw new InvalidArgumentException('Choose a start date on or before the end date.');
        }

        [$header, $rows] = match ($dataset) {
            'products' => $this->products(),
            'customers' => $this->customers(),
            'suppliers' => $this->suppliers(),
            'sales' => $this->sales((string) $from, (string) $to),
            'purchases' => $this->purchases((string) $from, (string) $to),
        };

        $this->audit->record('export.'.$dataset, after: $ranged ? ['from' => $from, 'to' => $to] : null, actorUserId: (int) $by->id);

        return self::write($header, $rows);
    }

    /** @return array{0: list<string>, 1: list<object>} */
    private function products(): array
    {
        return [['branch', 'product_id', 'product', 'counted', 'on_hand_units', 'quarantine_units', 'with_supplier_units'], DB::select(
            "select b.code as branch, t.product_id, p.brand_name as product,
                    case when coalesce(c.counted, false) then 'yes' else 'no' end as counted,
                    coalesce(sum(s.quantity_base_units) filter (where s.stock_state = 'saleable'), 0) as on_hand_units,
                    coalesce(sum(s.quantity_base_units) filter (where s.stock_state = 'quarantine'), 0) as quarantine_units,
                    coalesce(sum(s.quantity_base_units) filter (where s.stock_state = 'with_supplier'), 0) as with_supplier_units
               from tenant_products t
               join products p on p.id = t.product_id
               join branches b on b.tenant_id = t.tenant_id and b.id = t.branch_id
               left join product_costs c on c.tenant_id = t.tenant_id and c.branch_id = t.branch_id and c.product_id = t.product_id
               left join stock_balances s on s.tenant_id = t.tenant_id and s.branch_id = t.branch_id and s.product_id = t.product_id
              group by b.code, t.product_id, p.brand_name, c.counted
              order by b.code, p.brand_name, t.product_id",
        )];
    }

    /** @return array{0: list<string>, 1: list<object>} */
    private function customers(): array
    {
        return [['branch', 'customer_id', 'name', 'phone', 'credit_limit_paisa', 'khata_balance_paisa'], DB::select(
            'select b.code as branch, c.id as customer_id, c.name, c.phone, c.credit_limit_paisa,
                    coalesce(k.balance_paisa, 0) as khata_balance_paisa
               from customers c
               join branches b on b.tenant_id = c.tenant_id and b.id = c.branch_id
               left join khata_balances k on k.tenant_id = c.tenant_id and k.customer_id = c.id
              where not c.is_suspense
              order by b.code, c.name, c.id',
        )];
    }

    /** @return array{0: list<string>, 1: list<object>} */
    private function suppliers(): array
    {
        return [['branch', 'supplier_id', 'supplier', 'balance_paisa', 'last_payment_on', 'last_payment_paisa'], DB::select(
            'select b.code as branch, s.id as supplier_id, s.name as supplier, coalesce(sb.balance_paisa, 0) as balance_paisa,
                    p.paid_on::text as last_payment_on, p.amount_paisa as last_payment_paisa
               from suppliers s
               join branches b on b.tenant_id = s.tenant_id and b.id = s.branch_id
               left join supplier_balances sb on sb.tenant_id = s.tenant_id and sb.supplier_id = s.id
               left join lateral (select paid_on, amount_paisa from supplier_payments x where x.tenant_id = s.tenant_id and x.supplier_id = s.id
                                  order by paid_on desc, id desc limit 1) p on true
              order by b.code, s.name, s.id',
        )];
    }

    /** @return array{0: list<string>, 1: list<object>} */
    private function sales(string $from, string $to): array
    {
        return [['business_date', 'branch', 'receipt_number', 'occurred_at', 'product_id', 'product', 'quantity_base_units', 'paid_paisa', 'cost_paisa', 'returned_base_units', 'voided'], DB::select(
            "select d.business_date::text as business_date, b.code as branch, sb.receipt_number,
                    to_char(sb.occurred_at at time zone 'Asia/Karachi', 'YYYY-MM-DD\"T\"HH24:MI:SS\"+05:00\"') as occurred_at,
                    l.product_id, p.brand_name as product, l.quantity_base_units, l.paid_paisa, l.cost_paisa, l.returned_base_units,
                    case when sb.voided then 'yes' else 'no' end as voided
               from sale_lines l
               join sale_bills sb on sb.tenant_id = l.tenant_id and sb.id = l.sale_bill_id
               join documents d on d.tenant_id = sb.tenant_id and d.id = sb.document_id
               join branches b on b.tenant_id = sb.tenant_id and b.id = sb.branch_id
               join products p on p.id = l.product_id
              where d.business_date between ?::date and ?::date
              order by d.business_date, sb.occurred_at, sb.id, l.line_id",
            [$from, $to],
        )];
    }

    /** @return array{0: list<string>, 1: list<object>} */
    private function purchases(string $from, string $to): array
    {
        return [['invoice_date', 'branch', 'supplier', 'invoice_number', 'product_id', 'product', 'pack_units', 'billed_packs', 'bonus_packs', 'rate_paisa', 'discount_paisa', 'tax_paisa'], DB::select(
            'select si.invoice_date::text as invoice_date, b.code as branch, s.name as supplier, si.invoice_number,
                    l.product_id, p.brand_name as product, k.pack_units, l.billed_packs, l.bonus_packs, l.rate_paisa, l.discount_paisa, l.tax_paisa
               from supplier_invoice_lines l
               join supplier_invoices si on si.tenant_id = l.tenant_id and si.id = l.supplier_invoice_id
               join suppliers s on s.tenant_id = si.tenant_id and s.id = si.supplier_id
               join branches b on b.tenant_id = si.tenant_id and b.id = si.branch_id
               join products p on p.id = l.product_id
               join packs k on k.id = l.pack_id
              where si.invoice_date between ?::date and ?::date
              order by si.invoice_date, si.id, l.line_no',
            [$from, $to],
        )];
    }

    /**
     * @param  list<string>  $header
     * @param  list<object>  $rows
     */
    private static function write(array $header, array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $header, ',', '"', '', "\n");
        foreach ($rows as $row) {
            $cells = [];
            foreach ($header as $column) {
                $value = $row->{$column};
                $value = $value === null ? '' : (string) $value;
                if (in_array($column, self::TEXT, true) && preg_match('/^[=+\-@\t\r]/', $value) === 1) {
                    $value = "'".$value;
                }
                $cells[] = $value;
            }
            fputcsv($out, $cells, ',', '"', '', "\n");
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    private static function isDate(?string $value): bool
    {
        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }
}
