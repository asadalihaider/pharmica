<?php

namespace Tests\Feature\Posting;

use Illuminate\Support\Str;
use Tests\Support\SalesFixtures;
use Tests\TestCase;

/**
 * TXN-1's invariant, proven by a fuzz test: any decodable signed sale posts, possibly
 * with flags. Sales are random but valid against sale.schema.json, sent out of order and
 * serialised in different ways, with values across the whole range the schema allows,
 * including its limits (Q-043). Set FUZZ_SEED to replay a run.
 */
class FuzzTest extends TestCase
{
    use SalesFixtures;

    private const DOCUMENTS = 60;

    private const MAX_PAISA = 1_000_000_000_000;

    private array $acme;

    private array $device;

    /** @var list<array{product_id: int, pack_id: int}> */
    private array $products = [];

    /** @var list<int> */
    private array $batches = [];

    private int $customer;

    public function test_TXN_1_fuzz_every_decodable_signed_sale_posts(): void
    {
        $seed = (int) (getenv('FUZZ_SEED') ?: random_int(1, PHP_INT_MAX));
        mt_srand($seed);
        $context = "FUZZ_SEED={$seed}";

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme);
        foreach (range(1, 4) as $i) {
            $this->products[] = $this->makeProduct("Product {$i}");
        }
        $this->batches[] = $this->makeBatch($this->acme, $this->products[0]['product_id']);
        $this->customer = $this->makeCustomer($this->acme);

        $items = [];
        $lineCount = 0;
        foreach (range(1, self::DOCUMENTS) as $sequence) {
            $sale = $this->randomSale($sequence);
            $lineCount += count($sale['body']['lines']);
            $items[] = $this->item($this->device, $sale, $this->randomSerialisation($sale));
        }

        shuffle($items);
        foreach (array_chunk($items, mt_rand(1, 9)) as $batch) {
            $response = $this->send($this->device, $batch);
            $response->assertOk();
            foreach ($response->json('results') as $result) {
                $this->assertSame('acknowledged', $result['status'], $context);
            }
        }

        $statuses = $this->fixture()->table('document_postings')->pluck('status')->countBy()->all();
        $this->assertSame(self::DOCUMENTS, ($statuses['posted'] ?? 0) + ($statuses['posted_flagged'] ?? 0), $context.' '.json_encode($statuses));
        $this->assertSame(self::DOCUMENTS, $this->fixture()->table('documents')->count(), $context);
        $this->assertSame($lineCount, $this->fixture()->table('stock_movements')->count(), $context);

        $drift = $this->fixture()->select(
            'select b.product_id from stock_balances b
             left join (select tenant_id, branch_id, product_id, stock_state, sum(quantity_base_units) as q
                        from stock_movements group by 1, 2, 3, 4) m using (tenant_id, branch_id, product_id, stock_state)
             where b.quantity_base_units is distinct from m.q'
        );
        $this->assertSame([], $drift, $context);
    }

    private function randomSale(int $sequence): array
    {
        $lines = [];
        foreach (range(1, $sequence === 1 ? 500 : mt_rand(1, 5)) as $_) {
            $lines[] = $this->randomLine();
        }

        $body = [];
        $tenders = [];
        foreach (range(1, $this->pick([0, mt_rand(1, 3), 20])) as $_) {
            $method = $this->pick(['cash', 'card', 'jazzcash', 'easypaisa', 'raast', 'udhaar']);
            $tender = ['method' => $method, 'amount_paisa' => $this->pick([1, mt_rand(1, 5_000_000), self::MAX_PAISA])];
            if (in_array($method, ['card', 'jazzcash', 'easypaisa', 'raast'], true)) {
                $tender['reference'] = 'REF'.mt_rand(1000, 9999);
            }
            $tenders[] = $tender;
        }
        $body['tenders'] = $tenders;

        $customer = $this->pick([
            null,
            ['kind' => 'existing', 'customer_id' => $this->customer],
            ['kind' => 'existing', 'customer_id' => $this->pick([mt_rand(100_000, 200_000), PHP_INT_MAX])],
            ['kind' => 'new', 'client_uuid' => (string) Str::uuid7(), 'name' => 'Walk-in '.mt_rand(), 'phone' => '0300'.mt_rand(1000000, 9999999)],
        ]);
        $udhaar = in_array('udhaar', array_column($tenders, 'method'), true);
        if ($customer !== null || $udhaar) {
            $body['customer'] = $customer ?? ['kind' => 'existing', 'customer_id' => $this->customer];
        }

        $body['cash_rounding_paisa'] = $this->pick([mt_rand(-99, 99), -self::MAX_PAISA, self::MAX_PAISA]);
        $body['total_paisa'] = $this->pick([mt_rand(0, 10_000_000), self::MAX_PAISA]);

        // Any RFC 3339 instant with an offset, including offsets wider than PostgreSQL accepts.
        $offset = $this->pick(['Z', 'z', '+05:00', '-23:59', '+23:59', '+14:00', '-00:30', sprintf('%s%02d:%02d', $this->pick(['+', '-']), mt_rand(0, 23), mt_rand(0, 59))]);
        $date = sprintf('%04d-%02d-%02d', $this->pick([2000, 2100, mt_rand(2000, 2100)]), mt_rand(1, 12), mt_rand(1, 28));
        $time = sprintf('%02d:%02d:%02d', mt_rand(0, 23), mt_rand(0, 59), mt_rand(0, 59)).$this->pick(['', '.5', '.123456', '.123456789']);

        return $this->sale($this->device, $sequence, $lines, [
            'captured_offline' => (bool) mt_rand(0, 1),
            'occurred_at' => $date.$this->pick(['T', 't']).$time.$offset,
            'business_date' => $date,
            'receipt_number' => $this->pick(['B1-W1-E1-'.str_pad((string) $sequence, 6, '0', STR_PAD_LEFT), '', 'رسید-'.$sequence]),
        ], $body);
    }

    private function randomLine(): array
    {
        $product = $this->pick($this->products);
        $item = match (mt_rand(1, 4)) {
            1, 2 => ['kind' => 'product', 'product_id' => $product['product_id'], 'pack_id' => $product['pack_id'], 'conversion_version' => mt_rand(1, 3)],
            3 => ['kind' => 'product', 'product_id' => $this->pick([mt_rand(500_000, 900_000), PHP_INT_MAX]), 'pack_id' => mt_rand(1, PHP_INT_MAX), 'conversion_version' => mt_rand(1, PHP_INT_MAX)],
            4 => ['kind' => 'provisional', 'client_uuid' => (string) Str::uuid7()] + $this->pick([['scan_code' => '0'.mt_rand()], ['name' => 'Item '.mt_rand()], ['scan_code' => (string) mt_rand(), 'name' => 'Both']]),
        };

        // The full range sale.schema.json allows (Q-043).
        $quantity = $this->pick([1, mt_rand(1, 100), mt_rand(1, 1_000_000), 1_000_000]);
        $line = $this->saleLine(0, 0, $quantity, [
            'item' => $item,
            'pack_units' => $this->pick([1, mt_rand(1, 100), 1_000_000]),
            'pack_mrp_paisa' => $this->pick([0, mt_rand(0, 500_000), self::MAX_PAISA]),
            'pack_price_paisa' => $this->pick([0, mt_rand(0, 500_000), self::MAX_PAISA]),
            'line_amount_paisa' => $this->pick([0, mt_rand(0, 9_000_000), self::MAX_PAISA]),
            'discount_paisa' => $this->pick([0, mt_rand(0, 1000), self::MAX_PAISA]),
            'batch_source' => $this->pick(['scanned', 'open_pack', 'picked', 'unconfirmed']),
            'tax_treatment' => $this->pick([
                ['profile' => 'unregistered_retailer', 'output_tax_paisa' => 0],
                ['profile' => 'registered', 'output_tax_paisa' => $this->pick([mt_rand(0, 5000), self::MAX_PAISA])],
            ]),
            'rx' => $this->randomRx(),
        ]);

        $batch = $this->pick([null, ['batch_id' => $this->batches[0]], ['batch_id' => $this->pick([mt_rand(10_000, 20_000), PHP_INT_MAX])], ['number' => 'L'.mt_rand(), 'expiry' => $this->pick(['2000-01-01', '2100-12-31', '2027-0'.mt_rand(1, 9).'-15'])]]);
        if ($batch !== null) {
            $line['batch'] = $batch;
        }
        if (mt_rand(0, 3) === 0) {
            $line['scan_raw'] = '01'.mt_rand().'17270131';
        }
        if (mt_rand(0, 4) === 0) {
            $line['approval_ref'] = $this->pick([null, mt_rand(1, 1000)]);
        }
        if ($line['rx']['capture_level'] === 'full_record' || mt_rand(0, 5) === 0) {
            $line['dispensed_by_user_id'] = mt_rand(1, 50);
        }

        return $line;
    }

    private function randomRx(): array
    {
        return match ($this->pick(['none', 'acknowledgement', 'prescription_reference', 'full_record'])) {
            'none' => ['capture_level' => 'none'],
            'acknowledgement' => ['capture_level' => 'acknowledgement', 'acknowledged' => true],
            'prescription_reference' => ['capture_level' => 'prescription_reference', 'prescription_ref' => ['prescriber_name' => 'Dr Khan', 'prescription_number' => (string) mt_rand()]],
            'full_record' => ['capture_level' => 'full_record', 'full_record' => [
                'prescriber' => $this->pick([['kind' => 'existing', 'prescriber_id' => mt_rand(1, 99)], ['kind' => 'new', 'client_uuid' => (string) Str::uuid7(), 'name' => 'Dr Ali', 'registration_number' => 'PMC-'.mt_rand()]]),
                'patient' => $this->pick([['kind' => 'existing', 'patient_id' => mt_rand(1, 99)], ['kind' => 'new', 'client_uuid' => (string) Str::uuid7(), 'name' => 'Sana', 'address' => 'Lahore']]),
                'directions' => $this->pick(['', '1 tab twice daily']),
                'original_reference' => 'REG-'.mt_rand(),
            ]],
        };
    }

    /** The device decides how it serialises; the server must accept any valid JSON form. */
    private function randomSerialisation(array $sale): string
    {
        return match (mt_rand(1, 4)) {
            1 => json_encode($sale, JSON_UNESCAPED_SLASHES),
            2 => json_encode($sale, JSON_PRETTY_PRINT),
            3 => json_encode($this->shuffleKeys($sale), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            4 => " \n".json_encode($sale)."\n",
        };
    }

    private function shuffleKeys(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(fn ($v) => is_array($v) ? $this->shuffleKeys($v) : $v, $value);
        }

        $keys = array_keys($value);
        shuffle($keys);
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = is_array($value[$key]) ? $this->shuffleKeys($value[$key]) : $value[$key];
        }

        return $out;
    }

    private function pick(array $options): mixed
    {
        return $options[mt_rand(0, count($options) - 1)];
    }
}
