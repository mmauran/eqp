<?php
declare(strict_types=1);

namespace App;

/** Due dates and reminder status. All dates are local YYYY-MM-DD strings. */
final class Maintenance
{
    public const TYPES = ['service' => 'Service', 'calibration' => 'Calibration'];
    public const RESULTS = ['passed' => 'Passed', 'remarks' => 'Passed with remarks', 'failed' => 'Failed'];
    public const DEFAULT_REMINDER_DAYS = 14;

    public function __construct(private readonly Db $db, private readonly string $timezone)
    {
    }

    public function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone($this->timezone)))->format('Y-m-d');
    }

    public function reminderDays(): int
    {
        $value = $this->db->value("SELECT value FROM app_settings WHERE name = 'reminder_days'");
        return $value === false ? self::DEFAULT_REMINDER_DAYS : (int)$value;
    }

    /** 'overdue', 'due' (within the reminder window) or 'ok'. */
    public function state(string $nextDue): string
    {
        $today = $this->today();
        if ($nextDue < $today) {
            return 'overdue';
        }
        $limit = (new \DateTimeImmutable($today))->modify('+' . $this->reminderDays() . ' days')->format('Y-m-d');
        return $nextDue <= $limit ? 'due' : 'ok';
    }

    /** Adds months without spilling into the following month (31 Jan + 1 = 28/29 Feb). */
    public static function addMonths(string $date, int $months): string
    {
        $from = new \DateTimeImmutable($date);
        $target = $from->modify('first day of this month')->modify("+$months months");
        return $target->format('Y-m-') . sprintf('%02d', min((int)$from->format('j'), (int)$target->format('t')));
    }

    public static function isDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d !== false && $d->format('Y-m-d') === $value && $value >= '1950-01-01' && $value <= '2100-12-31';
    }

    /** Schedules of non-retired equipment, optionally for one ward and a date range, soonest first. */
    public function schedules(?int $wardId, ?string $from = null, ?string $to = null): array
    {
        $sql = "SELECT p.*, e.name, e.asset_number, w.name AS ward FROM maintenance_plans p
            JOIN equipment e ON e.id = p.equipment_id JOIN wards w ON w.id = e.ward_id WHERE e.status <> 'retired'";
        $params = [];
        foreach ([['e.ward_id = ?', $wardId], ['p.next_due >= ?', $from], ['p.next_due <= ?', $to]] as [$clause, $value]) {
            if ($value !== null) {
                $sql .= " AND $clause";
                $params[] = $value;
            }
        }
        $rows = $this->db->all("$sql ORDER BY p.next_due, e.name, p.type", $params);
        return array_map(fn($r) => $r + ['state' => $this->state($r['next_due'])], $rows);
    }

    /** @return array{overdue:int,due:int} */
    public function counts(?int $wardId): array
    {
        $limit = (new \DateTimeImmutable($this->today()))->modify('+' . $this->reminderDays() . ' days')->format('Y-m-d');
        $counts = ['overdue' => 0, 'due' => 0];
        foreach ($this->schedules($wardId, null, $limit) as $row) {
            $counts[$row['state']]++;
        }
        return $counts;
    }
}
