<?php

namespace Tests\Feature\Returns;

use Illuminate\Support\Str;
use Tests\Support\DeviceFixtures;
use Tests\Support\HardeningFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\ProfileFixtures;
use Tests\Support\ReturnFixtures;
use Tests\TestCase;

/**
 * Slice 12: approvals at the counter (PRM-2, RET-2, RET-3; Q-162; sync-api.yaml /approvals,
 * ApprovalRequest, ApprovalResponse; core-tables.md section 19b `approvals` and Permissions).
 *
 * The approver is checked with their PIN as for /users/profile (wrong_pin for a wrong PIN, a user
 * of another branch or store, or one without a PIN), then their role's permission
 * (not_permitted). Owners and managers may approve both actions; QPs and cashiers neither. The
 * approver may be the user who started it. Wrong PINs are rate-limited per user and per device:
 * these tests expect a 429 by the 10th wrong PIN for one user, as the profile tests do.
 */
class ApprovalsTest extends TestCase
{
    use DeviceFixtures, HardeningFixtures, LedgerFixtures, ProfileFixtures, ReturnFixtures;

    private array $acme;

    private array $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = $this->makeTenant('acme');
        $this->device = $this->makeDevice($this->acme, 'W1');
    }

    public function test_PRM_2_approval_needs_pin_and_permission(): void
    {
        $owner = $this->userWithPin($this->acme, 'owner@acme.example', '9999', 'owner');
        $manager = $this->userWithPin($this->acme, 'manager@acme.example', '4321', 'manager');
        $qp = $this->userWithPin($this->acme, 'qp@acme.example', '2222', 'qp');
        $cashier = $this->userWithPin($this->acme, 'cashier@acme.example', '1111', 'cashier');

        foreach (['return_without_bill', 'void_bill'] as $action) {
            foreach ([$owner => '9999', $manager => '4321'] as $approver => $pin) {
                $response = $this->approve($this->device, $action, $approver, $pin, $cashier)->assertCreated();
                $this->assertServerMeta($response);
                $this->assertSame($approver, $response->json('approver_user_id'));
                $row = $this->approvalRow((string) $response->json('approval_id'));
                $this->assertNotNull($row, "{$action} by {$approver} is recorded");
                $this->assertSame(
                    [$action, $this->device['device_id'], $approver, $cashier, null],
                    [$row->action, (int) $row->device_id, (int) $row->approver_user_id, (int) $row->started_by_user_id, $row->used_by_document_id],
                );
            }

            foreach ([$qp => '2222', $cashier => '1111'] as $approver => $pin) {
                $refused = $this->approve($this->device, $action, $approver, $pin, $cashier);
                $this->assertError($refused, 403);
                $this->assertSame('not_permitted', $refused->json('error'), "{$action} by user {$approver}");
            }
        }

        // A wrong PIN, a user of another branch or store, or a user without a PIN: wrong_pin.
        $branch = $this->makeBranch($this->acme, 'B2');
        $elsewhere = $this->userWithPin($branch, 'b2@acme.example', '5555', 'manager');
        $bravo = $this->makeTenant('bravo');
        $bravoManager = $this->userWithPin($bravo, 'manager@bravo.example', '6666', 'manager');
        $noPin = $this->makeUser($this->acme, 'manager', 'nopin@acme.example');
        foreach ([[$manager, '0000'], [$elsewhere, '5555'], [$bravoManager, '6666'], [$noPin, '1234'], [999_999, '1234']] as [$user, $pin]) {
            $refused = $this->approve($this->device, 'void_bill', $user, $pin, $cashier);
            $this->assertError($refused, 403);
            $this->assertSame('wrong_pin', $refused->json('error'), "user {$user}");
        }

        // A bad request is 400; no device token is 401.
        $this->assertError($this->approve($this->device, 'discount', $manager, '4321', $cashier), 400);
        $this->assertError($this->approve($this->device, 'void_bill', $manager, '12', $cashier), 400);
        $this->assertError($this->withoutToken()->postJson('/api/v1/approvals', ['action' => 'void_bill', 'approver_user_id' => $manager, 'pin' => '4321', 'started_by_user_id' => $cashier]), 401);
        $this->assertSame(4, (int) $this->fixture()->selectOne('select count(*) as n from approvals')->n, 'refusals record nothing');
    }

    public function test_PRM_2_approval_by_own_pin_flagged_self_approval(): void
    {
        $manager = $this->userWithPin($this->acme, 'manager@acme.example', '4321', 'manager');
        $product = $this->makeProduct();
        $this->activateProduct($this->acme, $product);

        // A manager at the counter approves their own return without a bill (Q-162).
        $approval = $this->approvalId($this->device, 'return_without_bill', $manager, '4321', $manager);
        $return = $this->noBillReturn($this->device, 1, $product['product_id'], 2, 200, $approval, ['cashier_user_id' => $manager]);
        $this->sendSale($this->device, $return)->assertOk();

        $this->assertSame('posted_flagged', $this->postingOf($return['doc_id'])->status);
        $this->assertSame(['SELF_APPROVAL'], $this->flagsOf($return['doc_id']));
        $this->assertSame(2, $this->balance($this->acme, $product['product_id'], 'quarantine'));
    }

    public function test_PRM_2_approval_rate_limited(): void
    {
        $manager = $this->userWithPin($this->acme, 'manager@acme.example', '4321', 'manager');

        $statuses = [];
        for ($i = 1; $i <= 10 && ! in_array(429, $statuses, true); $i++) {
            $statuses[] = $this->approve($this->device, 'void_bill', $manager, '0000', $manager)->getStatusCode();
        }
        $this->assertContains(429, $statuses, 'repeated wrong PINs for one user are limited');
        $limited = $this->approve($this->device, 'void_bill', $manager, '4321', $manager);
        $this->assertError($limited, 429);
        $this->assertSame(0, (int) $this->fixture()->selectOne('select count(*) as n from approvals')->n);

        // The limit is per user: another manager on the same counter still gets through.
        $other = $this->userWithPin($this->acme, 'second@acme.example', '7777', 'manager');
        $this->approve($this->device, 'void_bill', $other, '7777', $other)->assertCreated();
        $this->assertTrue(Str::isUuid((string) $this->fixture()->selectOne('select id from approvals')->id));
    }
}
