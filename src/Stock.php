<?php
declare(strict_types=1);

namespace App;

final class Stock
{
    /** Changes a part's quantity and logs the movement. Call inside a transaction, after checking the balance. */
    public static function apply(App $app, int $partId, string $type, int $change, int $balance, ?int $wardId, ?int $equipmentId, string $note): void
    {
        $app->db->update('parts', $partId, ['quantity' => $balance]);
        $app->db->insert('part_movements', [
            'part_id' => $partId, 'type' => $type, 'change' => $change, 'balance' => $balance,
            'ward_id' => $wardId, 'equipment_id' => $equipmentId, 'note' => $note, 'user_id' => $app->user['id'],
        ]);
        $app->audit($type, 'part', $partId, ['quantity' => [$balance - $change, $balance]]);
    }
}
