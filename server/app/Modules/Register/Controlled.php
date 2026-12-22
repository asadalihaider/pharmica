<?php

namespace App\Modules\Register;

use Illuminate\Database\Connection;

/** Which products are controlled under the rule version in force (CAT-2, RX-2, SAF-4). */
final class Controlled
{
    /** SQL for the ids of controlled products. */
    public const SQL = 'select p.id from products p
        join concept_classifications c on c.concept_id = p.concept_id and c.controlled
         and c.rule_version_id = (select id from rule_versions where in_force_from <= current_date order by in_force_from desc limit 1)';

    /**
     * @param  list<int>  $productIds
     * @return list<int>
     */
    public static function among(Connection $db, array $productIds): array
    {
        return array_map(fn (object $r) => (int) $r->id, $db->select(
            self::SQL.' where p.id = any(?::bigint[])', ['{'.implode(',', array_unique($productIds)).'}'],
        ));
    }
}
