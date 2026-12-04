<?php
declare(strict_types=1);

namespace App\Controllers;

use App\App;
use App\Auth;
use App\HttpError;
use App\Maintenance;
use App\Response;
use App\Stock;

final class MaintenanceController
{
    private const PART_ROWS = 5;

    public function __construct(private readonly App $app, private readonly EquipmentController $equipment)
    {
    }

    /** Reminder lists (overdue, due soon) and a month calendar of due dates. */
    public function index(): Response
    {
        $m = $this->app->maintenance;
        $scope = Auth::wardScope($this->app->user);
        $today = $m->today();
        $month = $this->app->str('month', true);
        if (!preg_match('/^(19|20)\d\d-(0[1-9]|1[0-2])$/', $month)) {
            $month = substr($today, 0, 7);
        }
        $first = new \DateTimeImmutable("$month-01");
        $byDay = [];
        foreach ($m->schedules($scope, "$month-01", $first->format('Y-m-t')) as $row) {
            $byDay[(int)substr($row['next_due'], 8)][] = $row;
        }
        $days = [];
        for ($d = 1; $d <= (int)$first->format('t'); $d++) {
            $date = sprintf('%s-%02d', $month, $d);
            $days[] = ['number' => $d, 'date' => $date, 'label' => (new \DateTimeImmutable($date))->format('D j M'), 'today' => $date === $today, 'items' => $byDay[$d] ?? []];
        }
        $reminders = $m->schedules($scope, null, (new \DateTimeImmutable($today))->modify('+' . $m->reminderDays() . ' days')->format('Y-m-d'));

        return $this->app->view('maintenance/index.twig', [
            'overdue' => array_filter($reminders, static fn($r) => $r['state'] === 'overdue'),
            'due' => array_filter($reminders, static fn($r) => $r['state'] === 'due'),
            'reminder_days' => $m->reminderDays(),
            'title' => $first->format('F Y'),
            'previous' => $first->modify('-1 month')->format('Y-m'),
            'next' => $first->modify('+1 month')->format('Y-m'),
            'blanks' => (int)$first->format('N') - 1, // weeks start on Monday
            'days' => $days,
            'types' => Maintenance::TYPES,
        ]);
    }

    /** Set, change or remove the service or calibration interval of one item. */
    public function schedule(string $id): Response
    {
        $app = $this->app;
        $item = $this->equipment->find((int)$id);
        $back = "/equipment/{$item['id']}";
        $type = $app->str('type');
        if (!isset(Maintenance::TYPES[$type])) {
            throw new HttpError(404, 'Unknown schedule type.');
        }
        $old = $app->db->one('SELECT interval_months, next_due FROM maintenance_plans WHERE equipment_id = ? AND type = ?', [$item['id'], $type]);
        if ($app->str('remove') === '1') {
            if ($old) {
                $app->db->transaction(function () use ($app, $item, $type, $old) {
                    $app->db->exec('DELETE FROM maintenance_plans WHERE equipment_id = ? AND type = ?', [$item['id'], $type]);
                    $app->audit("remove_{$type}_schedule", 'equipment', $item['id'], App::diff($old, ['interval_months' => null, 'next_due' => null]));
                });
            }
            return $app->redirect($back, 'Schedule removed.');
        }

        $months = $app->str('interval_months');
        if (!preg_match('/^\d{1,3}$/', $months) || $months < 1 || $months > 120) {
            return $app->redirect($back, 'Enter an interval from 1 to 120 months.');
        }
        $nextDue = $app->str('next_due');
        if ($nextDue === '') {
            // Count from the last time the work was done, or from today if never recorded.
            $last = $app->db->value('SELECT MAX(done_on) FROM maintenance_records WHERE equipment_id = ? AND type = ?', [$item['id'], $type]);
            $nextDue = Maintenance::addMonths($last ?: $app->maintenance->today(), (int)$months);
        } elseif (!Maintenance::isDate($nextDue)) {
            return $app->redirect($back, 'Enter a real next due date.');
        }
        $data = ['interval_months' => (int)$months, 'next_due' => $nextDue];
        $changes = App::diff($old ?? [], $data);
        if ($changes) {
            $app->db->transaction(function () use ($app, $item, $type, $data, $changes) {
                $app->db->exec('INSERT INTO maintenance_plans (equipment_id, type, interval_months, next_due) VALUES (?, ?, ?, ?)
                    ON CONFLICT (equipment_id, type) DO UPDATE SET interval_months = excluded.interval_months, next_due = excluded.next_due',
                    [$item['id'], $type, $data['interval_months'], $data['next_due']]);
                $app->audit("set_{$type}_schedule", 'equipment', $item['id'], $changes);
            });
        }
        return $app->redirect($back, 'Schedule saved.');
    }

    public function form(string $id): Response
    {
        $item = $this->open((int)$id);
        $type = $this->app->str('type', true);
        return $this->render($item, [
            'type' => isset(Maintenance::TYPES[$type]) ? $type : 'service',
            'done_on' => $this->app->maintenance->today(),
            'performed_by' => $this->app->user['name'],
        ]);
    }

    public function store(string $id): Response
    {
        $app = $this->app;
        $db = $app->db;
        $item = $this->open((int)$id);
        $values = [];
        foreach (['type', 'done_on', 'performed_by', 'result', 'work', 'next_due'] as $key) {
            $values[$key] = $app->str($key);
        }

        $errors = [];
        if (!isset(Maintenance::TYPES[$values['type']])) {
            $errors['type'] = 'Choose service or calibration.';
        }
        if (!Maintenance::isDate($values['done_on']) || $values['done_on'] > $app->maintenance->today()) {
            $errors['done_on'] = 'Enter a real date, not in the future.';
        }
        if ($values['performed_by'] === '' || mb_strlen($values['performed_by']) > 100) {
            $errors['performed_by'] = 'Enter who did the work (up to 100 characters).';
        }
        if (!isset(Maintenance::RESULTS[$values['result']])) {
            $errors['result'] = 'Choose a result.';
        }
        if ($values['work'] === '' || mb_strlen($values['work']) > 2000) {
            $errors['work'] = 'Describe the work (up to 2000 characters).';
        }
        $plan = $db->one('SELECT * FROM maintenance_plans WHERE equipment_id = ? AND type = ?', [$item['id'], $values['type']]);
        if ($values['next_due'] !== '') {
            if (!$plan) {
                $errors['next_due'] = 'Set an interval for this item first, or leave this blank.';
            } elseif (!Maintenance::isDate($values['next_due']) || $values['next_due'] <= $values['done_on']) {
                $errors['next_due'] = 'The next due date must be after the date done.';
            }
        }

        // Parts used: merge repeated rows, ignore empty ones.
        $usable = array_column($this->partsFor($item), null, 'id');
        $used = [];
        $rows = $app->post['parts'] ?? [];
        foreach (is_array($rows) ? array_slice($rows, 0, self::PART_ROWS) : [] as $row) {
            $partId = (string)($row['id'] ?? '');
            $qty = trim((string)($row['quantity'] ?? ''));
            if ($partId === '' && $qty === '') {
                continue;
            }
            if (!isset($usable[(int)$partId]) || !preg_match('/^\d{1,6}$/', $qty) || (int)$qty === 0) {
                $errors['parts'] = 'Each part line needs a part and a whole quantity above 0.';
                continue;
            }
            $used[(int)$partId] = ($used[(int)$partId] ?? 0) + (int)$qty;
        }
        if ($errors) {
            return $this->render($item, $values + ['parts' => $rows], $errors);
        }

        // The record, the stock deduction and the new due date succeed or fail together.
        try {
            $db->transaction(function () use ($app, $db, $item, $values, $plan, $used, $usable) {
                $latest = $db->value('SELECT MAX(done_on) FROM maintenance_records WHERE equipment_id = ? AND type = ?', [$item['id'], $values['type']]);
                $nextDue = $plan ? ($values['next_due'] ?: Maintenance::addMonths($values['done_on'], (int)$plan['interval_months'])) : null;
                $recordId = $db->insert('maintenance_records', ['equipment_id' => $item['id'], 'next_due' => $nextDue, 'user_id' => $app->user['id']] + $values);
                foreach ($used as $partId => $qty) {
                    $current = (int)$db->value('SELECT quantity FROM parts WHERE id = ?', [$partId]);
                    if ($qty > $current) {
                        throw new \DomainException("Only $current of {$usable[$partId]['name']} in stock.");
                    }
                    Stock::apply($app, $partId, 'use', -$qty, $current - $qty, null, $item['id'], Maintenance::TYPES[$values['type']] . " on {$values['done_on']}");
                    $db->insert('maintenance_parts', ['record_id' => $recordId, 'part_id' => $partId, 'quantity' => $qty]);
                }
                // Entering an older job (back-filling history) must not move the schedule.
                if ($plan && (!$latest || $values['done_on'] >= $latest)) {
                    $db->exec('UPDATE maintenance_plans SET next_due = ? WHERE equipment_id = ? AND type = ?', [$nextDue, $item['id'], $values['type']]);
                }
                $app->audit("record_{$values['type']}", 'equipment', $item['id'], [
                    'done_on' => [null, $values['done_on']],
                    'result' => [null, $values['result']],
                    'next_due' => [$plan['next_due'] ?? null, $nextDue],
                ]);
            });
        } catch (\DomainException $e) {
            return $this->render($item, $values + ['parts' => $rows], ['parts' => $e->getMessage()]);
        }
        return $app->redirect("/equipment/{$item['id']}", $values['result'] === 'failed'
            ? 'Recorded as failed. Update the equipment status if it should not be used.'
            : 'Work recorded.');
    }

    private function open(int $id): array
    {
        $item = $this->equipment->find($id);
        if ($item['status'] === 'retired') {
            throw new HttpError(403, 'This equipment is retired.');
        }
        return $item;
    }

    /** Active parts that fit this model, plus parts with no model listed. */
    private function partsFor(array $item): array
    {
        return $this->app->db->all('SELECT p.* FROM parts p WHERE p.active = 1 AND (
            NOT EXISTS (SELECT 1 FROM part_models m WHERE m.part_id = p.id)
            OR EXISTS (SELECT 1 FROM part_models m WHERE m.part_id = p.id AND m.make = ? AND m.model = ?)) ORDER BY p.name', [$item['make'], $item['model']]);
    }

    private function render(array $item, array $values, array $errors = []): Response
    {
        return $this->app->view('maintenance/form.twig', [
            'item' => $item, 'values' => $values, 'errors' => $errors,
            'types' => Maintenance::TYPES, 'results' => Maintenance::RESULTS,
            'parts' => $this->partsFor($item), 'rows' => range(0, self::PART_ROWS - 1),
        ], $errors ? 422 : 200);
    }
}
