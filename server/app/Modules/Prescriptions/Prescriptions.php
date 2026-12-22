<?php

namespace App\Modules\Prescriptions;

use App\Modules\Audit\Audit;
use App\Modules\Prescriptions\Exceptions\PhotoRefused;
use App\Modules\Tenancy\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prescriptions on the web (RX-4, SAF-5, PRM-5; Q-236, Q-240; core-tables.md section 19j), for the
 * user's branch, by a QP, manager or owner, in the caller's tenant transaction. The list carries no
 * patient detail. Opening a record or a photo and searching by patient are audit events, which
 * never hold a patient detail or the search text.
 */
final class Prescriptions
{
    public const MAX_PHOTOS = 10;

    public const MAX_PHOTO_BYTES = 8 * 1024 * 1024;

    private const DISK = 'prescriptions';

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly FilesystemManager $files,
        private readonly Audit $audit,
    ) {}

    /**
     * Newest first.
     *
     * @param  ?string  $patient  only records of patients whose name contains this
     * @return LengthAwarePaginator<int, object> id, level, receipt_number, occurred_at, voided, prescriber_name, medicines, photos
     */
    public function page(User $by, int $page, int $perPage, ?string $patient = null): LengthAwarePaginator
    {
        $this->authorize($by);
        $where = 'x.branch_id = ?';
        $bindings = [$by->branch_id];
        if ($patient !== null) {
            $where .= ' and x.patient_id in (select id from patients where strpos(lower(name), lower(?)) > 0)';
            $bindings[] = self::plain($patient);
        }

        $db = $this->db->connection();
        $total = (int) $db->selectOne("select count(*) as n from prescriptions x where {$where}", $bindings)->n;
        $rows = $db->select(
            "select x.id, x.level, x.prescriber_name, d.occurred_at, signed_document(d.inbox_id) ->> 'receipt_number' as receipt_number,
                    coalesce(b.voided, false) as voided,
                    (select string_agg(distinct p.brand_name, ', ') from prescription_lines l join products p on p.id = l.product_id
                      where l.tenant_id = x.tenant_id and l.prescription_id = x.id) as medicines,
                    (select count(*) from prescription_photos f where f.tenant_id = x.tenant_id and f.prescription_id = x.id) as photos
             from prescriptions x
             join documents d on d.tenant_id = x.tenant_id and d.id = x.document_id
             left join sale_bills b on b.tenant_id = d.tenant_id and b.document_id = d.id
             where {$where} order by d.occurred_at desc, x.id desc limit ? offset ?",
            [...$bindings, $perPage, ($page - 1) * $perPage],
        );

        return new LengthAwarePaginator($rows, $total, $perPage, $page);
    }

    /** Records that the user searched by patient name, never the name (SAF-5). */
    public function logPatientSearch(User $by): void
    {
        $this->authorize($by);
        $this->audit->record('prescription.patient_search', 'prescription');
    }

    /** Records that the user opened the prescription; call once, before showing record(). */
    public function logOpen(int $id, User $by): void
    {
        $this->authorize($by);
        $this->find($id, $by);
        $this->audit->record('prescription.open', 'prescription', $id);
    }

    /** @return object everything recorded: the prescription, its `lines` and `photos` (id, added_at, added_by) */
    public function record(int $id, User $by): object
    {
        $this->authorize($by);
        $record = $this->find($id, $by);
        $db = $this->db->connection();
        $record->lines = $db->select(
            'select p.brand_name as medicine, l.quantity_base_units, b.number as batch, l.directions, coalesce(u.name, u.email) as dispensed_by, l.dispensed_by_user_id
             from prescription_lines l join products p on p.id = l.product_id
             left join batches b on b.tenant_id = l.tenant_id and b.id = l.batch_id
             left join users u on u.tenant_id = l.tenant_id and u.id = l.dispensed_by_user_id
             where l.prescription_id = ? order by l.id',
            [$id],
        );
        $record->photos = $db->select(
            'select f.id, f.added_at, coalesce(u.name, u.email) as added_by from prescription_photos f
             join users u on u.tenant_id = f.tenant_id and u.id = f.added_by_user_id where f.prescription_id = ? order by f.id',
            [$id],
        );

        return $record;
    }

    /**
     * Attaches a photo to the record. The original prescription stays in the store's register (RX-4).
     *
     * @return int the prescription_photos.id
     *
     * @throws PhotoRefused
     */
    public function addPhoto(int $id, string $bytes, User $by): int
    {
        $this->authorize($by);
        if (strlen($bytes) > self::MAX_PHOTO_BYTES) {
            throw new PhotoRefused('The photo is larger than 8 MB.');
        }
        $mime = (@getimagesizefromstring($bytes) ?: [])['mime'] ?? null;
        if (! in_array($mime, ['image/jpeg', 'image/png'], true)) {
            throw new PhotoRefused('Add a JPEG or PNG photo.');
        }

        $db = $this->db->connection();

        return $db->transaction(function () use ($db, $id, $bytes, $mime, $by) {
            $record = $this->find($id, $by);
            // One photo at a time per record, so the limit holds.
            $db->select("select pg_advisory_xact_lock(hashtext('prescription_photos'), ?::int)", [$id % 2_147_483_647]);
            if ((int) $db->selectOne('select count(*) as n from prescription_photos where prescription_id = ?', [$id])->n >= self::MAX_PHOTOS) {
                throw new PhotoRefused('This record already has '.self::MAX_PHOTOS.' photos.');
            }

            $path = $record->tenant_id.'/'.Str::uuid()->toString().($mime === 'image/png' ? '.png' : '.jpg');
            $disk = $this->files->disk(self::DISK);
            // The file goes when the row does not stay.
            $db->afterRollBack(fn () => $disk->delete($path));
            try {
                $disk->put($path, $bytes);
                $photo = (int) $db->selectOne(
                    "insert into prescription_photos (tenant_id, legal_entity_id, branch_id, prescription_id, path, mime, bytes, sha256, added_at, added_by_user_id)
                     values (?, ?, ?, ?, ?, ?, ?, decode(?, 'hex'), now(), ?) returning id",
                    [$record->tenant_id, $record->legal_entity_id, $record->branch_id, $id, $path, $mime, strlen($bytes), hash('sha256', $bytes), $by->id],
                )->id;
            } catch (Throwable $e) {
                $disk->delete($path);

                throw $e;
            }
            $this->audit->record('prescription.photo_add', 'prescription', $id, after: ['photo_id' => $photo]);

            return $photo;
        });
    }

    /** @return ?object `mime` and `contents` of a photo, logged as opened; null when there is no such photo */
    public function openPhoto(int $photoId, User $by): ?object
    {
        $this->authorize($by);
        $photo = $this->db->connection()->selectOne(
            'select id, prescription_id, path, mime from prescription_photos where id = ? and branch_id = ?',
            [$photoId, $by->branch_id],
        );
        if ($photo === null) {
            return null;
        }
        $this->audit->record('prescription.photo_open', 'prescription', (int) $photo->prescription_id, after: ['photo_id' => $photoId]);

        return (object) ['mime' => $photo->mime, 'contents' => (string) $this->files->disk(self::DISK)->get($photo->path)];
    }

    private function authorize(User $by): void
    {
        if (! PrescriptionAccess::allows($by)) {
            throw new AuthorizationException('Only the QP, a manager or the owner can read prescriptions.');
        }
    }

    private function find(int $id, User $by): object
    {
        return $this->db->connection()->selectOne(
            "select x.*, d.occurred_at, signed_document(d.inbox_id) ->> 'receipt_number' as receipt_number, coalesce(b.voided, false) as voided,
                    r.registration_number, a.name as patient_name, a.address as patient_address
             from prescriptions x
             join documents d on d.tenant_id = x.tenant_id and d.id = x.document_id
             left join sale_bills b on b.tenant_id = d.tenant_id and b.document_id = d.id
             left join prescribers r on r.tenant_id = x.tenant_id and r.id = x.prescriber_id
             left join patients a on a.tenant_id = x.tenant_id and a.id = x.patient_id
             where x.id = ? and x.branch_id = ?",
            [$id, $by->branch_id],
        ) ?? throw new AuthorizationException("There is no prescription {$id} in this branch.");
    }

    /** The text with outer spaces removed and runs of spaces made one. */
    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
