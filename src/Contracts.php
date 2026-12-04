<?php
declare(strict_types=1);

namespace App;

/** Warranty and service contract expiry status. */
final class Contracts
{
    public const TYPES = ['warranty' => 'Warranty', 'service' => 'Service contract'];
    public const STATES = ['expired' => 'Expired', 'expiring' => 'Expiring soon', 'active' => 'Active', 'closed' => 'Closed'];
    public const DEFAULT_REMINDER_DAYS = 60;

    public function __construct(private readonly Db $db, private readonly Maintenance $calendar)
    {
    }

    public function reminderDays(): int
    {
        $value = $this->db->value("SELECT value FROM app_settings WHERE name = 'contract_reminder_days'");
        return $value === false ? self::DEFAULT_REMINDER_DAYS : (int)$value;
    }

    /** A contract is still valid on its expiry date. */
    public function state(array $contract): string
    {
        if ($contract['closed']) {
            return 'closed';
        }
        $today = $this->calendar->today();
        if ($contract['expiry_date'] < $today) {
            return 'expired';
        }
        $limit = (new \DateTimeImmutable($today))->modify('+' . $this->reminderDays() . ' days')->format('Y-m-d');
        return $contract['expiry_date'] <= $limit ? 'expiring' : 'active';
    }

    /** All contracts (or those covering one item), soonest expiry first, with state and item count. */
    public function all(?int $equipmentId = null): array
    {
        $rows = $this->db->all('SELECT c.*, (SELECT COUNT(*) FROM contract_equipment x WHERE x.contract_id = c.id) AS items FROM contracts c'
            . ($equipmentId === null ? '' : ' WHERE EXISTS (SELECT 1 FROM contract_equipment x WHERE x.contract_id = c.id AND x.equipment_id = ?)')
            . ' ORDER BY c.expiry_date, c.vendor', $equipmentId === null ? [] : [$equipmentId]);
        return array_map(fn($r) => $r + ['state' => $this->state($r)], $rows);
    }

    /** @return array{expired:int,expiring:int} */
    public function counts(): array
    {
        $states = array_count_values(array_column($this->all(), 'state'));
        return ['expired' => $states['expired'] ?? 0, 'expiring' => $states['expiring'] ?? 0];
    }
}
