<?php

namespace Tests\Feature\Prescriptions;

use App\Filament\Pages\PrescriptionsPage;
use App\Modules\Users\Permissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AuditFixtures;
use Tests\Support\CostingFixtures;
use Tests\Support\DeviceFixtures;
use Tests\Support\LedgerFixtures;
use Tests\Support\PrescriptionFixtures;
use Tests\Support\ReturnFixtures;
use Tests\Support\StoreSetupFixtures;
use Tests\TestCase;

/**
 * Slice 22b: the Prescriptions page (RX-4, SAF-5, PRM-5; Q-236, Q-240), /admin/prescriptions, for
 * QP, manager and owner. A table of `prescriptions` with the row actions `open` (read-only) and
 * `addPhoto` (photo); header actions `findPatient` (patient) and `clearPatient`. A photo is served
 * at /admin/prescriptions/photos/{id}. Files are on the private `prescriptions` disk.
 */
class PrescriptionScreenTest extends TestCase
{
    use AuditFixtures, CostingFixtures, DeviceFixtures, LedgerFixtures, PrescriptionFixtures, ReturnFixtures, StoreSetupFixtures;

    private array $acme;

    private array $device;

    private int $qp;

    private array $sale;

    private int $controlled;

    private int $referenced;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('prescriptions');
        $this->acme = $this->makeTenant('acme');
        $this->qp = $this->makeUser($this->acme, 'qp');
        $this->device = $this->makeDevice($this->acme);
        $xanax = $this->classified($this->acme, 'Xanax 0.5mg', 'full_record');
        $augmentin = $this->classified($this->acme, 'Augmentin 625mg', 'prescription_reference');
        $this->sale = $this->sale($this->device, 1, [
            $this->saleLine($xanax['product_id'], $xanax['pack_id'], 10, $this->fullRecord($this->qp)),
            $this->saleLine($augmentin['product_id'], $augmentin['pack_id'], 6, $this->reference('Dr Imran', 'OPD-9')),
        ], ['schema_version' => 2]);
        $this->sendSale($this->device, $this->sale)->assertOk();
        $id = fn (string $level) => (int) $this->fixture()->selectOne('select id from prescriptions where level = ?', [$level])->id;
        $this->controlled = $id('full_record');
        $this->referenced = $id('prescription_reference');
    }

    private function page(\Closure $test, ?int $user = null): mixed
    {
        return $this->onPanel($this->acme, $user ?? $this->qp, fn () => $test(Livewire::test(PrescriptionsPage::class)));
    }

    private function photoStatus(int $user, int $photo): int
    {
        return $this->statusFor($this->acme, $user, "/admin/prescriptions/photos/{$photo}");
    }

    public function test_PRM_5_page_only_for_qp_manager_and_owner(): void
    {
        foreach (['manager', 'owner'] as $role) {
            $this->assertSame(200, $this->statusFor($this->acme, $this->makeUser($this->acme, $role), '/admin/prescriptions'), $role);
        }
        $this->assertSame(200, $this->statusFor($this->acme, $this->qp, '/admin/prescriptions'));
        $this->assertSame(403, $this->statusFor($this->acme, $this->makeUser($this->acme, 'cashier'), '/admin/prescriptions'));
        // Who can read them is not the owner's choice.
        $this->assertStringNotContainsString('rescription', implode(' ', Permissions::LABELS));
    }

    public function test_SAF_5_list_shows_no_patient_details(): void
    {
        $text = $this->pageText($this->acme, $this->qp, '/admin/prescriptions');

        foreach ([$this->sale['receipt_number'], 'Xanax 0.5mg', 'Augmentin 625mg', 'Dr Saima Akhtar', 'Dr Imran'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        foreach (['Zubaida', 'Canal Road', 'One at night'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $text);
        }
        $this->assertSame([], $this->auditEvents($this->acme, 'prescription.open'));
    }

    public function test_SAF_5_opening_a_record_is_logged(): void
    {
        $this->page(fn ($page) => $page->mountTableAction('open', $this->controlled)
            ->assertSee('Zubaida Khatoon')->assertSee('14 Canal Road, Lahore')->assertSee('One at night')
            ->assertSee('REG-88')->assertSee('12345-P')->assertSee('qp@acme.example'));

        $events = $this->auditEvents($this->acme, 'prescription.open');
        $this->assertCount(1, $events);
        $this->assertSame([$this->qp, (string) $this->controlled], [(int) $events[0]->actor_user_id, $events[0]->subject_id]);
        $this->assertStringNotContainsString('Zubaida', json_encode($events));
    }

    public function test_SAF_5_patient_search_logged_without_the_text(): void
    {
        $this->page(fn ($page) => $page->callAction('findPatient', ['patient' => 'zubaida'])
            ->assertHasNoActionErrors()
            ->assertCanSeeTableRecords([$this->controlled])->assertCanNotSeeTableRecords([$this->referenced])
            ->callAction('clearPatient')
            ->assertCanSeeTableRecords([$this->controlled, $this->referenced]));
        $this->page(fn ($page) => $page->callAction('findPatient', ['patient' => 'nobody'])->assertCanNotSeeTableRecords([$this->controlled, $this->referenced]));
        // The signs % and _ are plain text, not wildcards.
        $this->page(fn ($page) => $page->callAction('findPatient', ['patient' => '%'])->assertCanNotSeeTableRecords([$this->controlled]));

        $events = $this->auditEvents($this->acme, 'prescription.patient_search');
        $this->assertCount(3, $events);
        $this->assertStringNotContainsStringIgnoringCase('zubaida', json_encode($events));
    }

    public function test_RX_4_photo_added_and_opened_privately(): void
    {
        $this->page(fn ($page) => $page->callTableAction('addPhoto', $this->controlled, ['photo' => UploadedFile::fake()->image('parchi.jpg', 600, 800)])->assertHasNoTableActionErrors());

        $photo = $this->fixture()->selectOne("select *, encode(sha256, 'hex') as hash from prescription_photos");
        $this->assertSame([$this->controlled, 'image/jpeg', $this->qp], [(int) $photo->prescription_id, $photo->mime, (int) $photo->added_by_user_id]);
        $this->assertStringNotContainsString('parchi', $photo->path);
        Storage::disk('prescriptions')->assertExists($photo->path);
        $bytes = Storage::disk('prescriptions')->get($photo->path);
        $this->assertSame([$photo->hash, (int) $photo->bytes], [hash('sha256', $bytes), strlen($bytes)]);

        session()->invalidate();
        Auth::forgetGuards();
        $response = $this->withSession([Auth::guard('web')->getName() => $this->qp])
            ->get($this->tenantUrl('acme', "/admin/prescriptions/photos/{$photo->id}"))->assertOk();
        $this->assertSame($bytes, $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        $this->assertSame(['prescription.photo_add', 'prescription.photo_open'],
            array_values(array_filter(array_map(fn ($e) => $e->action, $this->auditEvents($this->acme)), fn ($a) => str_starts_with($a, 'prescription.photo'))));
        $this->assertSame(403, $this->photoStatus($this->makeUser($this->acme, 'cashier'), (int) $photo->id));
        $bravo = $this->makeTenant('bravo');
        $this->assertSame(404, $this->statusFor($bravo, $this->makeUser($bravo, 'owner'), "/admin/prescriptions/photos/{$photo->id}"));
    }

    public function test_RX_4_photo_refusals(): void
    {
        $add = fn (UploadedFile $file) => $this->page(fn ($page) => $page->callTableAction('addPhoto', $this->controlled, ['photo' => $file])->assertHasTableActionErrors(['photo']));

        $add(UploadedFile::fake()->create('letter.pdf', 20, 'application/pdf'));
        $add(UploadedFile::fake()->image('big.jpg')->size(8 * 1024 + 1));
        // A file that only claims to be a picture.
        $add(UploadedFile::fake()->createWithContent('fake.jpg', '<script>alert(1)</script>'));
        $this->assertSame(0, $this->rowCount('prescription_photos'));

        $this->fixture()->insert(
            "insert into prescription_photos (tenant_id, legal_entity_id, branch_id, prescription_id, path, mime, bytes, sha256, added_at, added_by_user_id)
             select tenant_id, legal_entity_id, branch_id, id, 'p' || n, 'image/jpeg', 1, sha256('x'), now(), ? from prescriptions, generate_series(1, 10) n where id = ?",
            [$this->qp, $this->controlled],
        );
        $add(UploadedFile::fake()->image('eleventh.jpg'));
        $this->assertSame(10, $this->rowCount('prescription_photos'));
        $this->assertSame([], Storage::disk('prescriptions')->allFiles());
    }

    public function test_RX_4_voided_bill_keeps_its_prescription(): void
    {
        $this->fixture()->update('update sale_bills set voided = true');

        $this->assertStringContainsString('Voided', $this->pageText($this->acme, $this->qp, '/admin/prescriptions'));
        $this->assertSame(2, $this->rowCount('prescriptions'));
    }
}
