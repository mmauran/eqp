<?php
declare(strict_types=1);

namespace App\Controllers;

use App\App;
use App\Auth;
use App\HttpError;
use App\Maintenance;
use App\Response;

final class EquipmentController
{
    public const STATUSES = [
        'in_service' => 'In service',
        'under_repair' => 'Under repair',
        'out_of_service' => 'Out of service',
        'retired' => 'Retired',
    ];
    private const PER_PAGE = 25;
    private const SELECT = 'SELECT e.*, w.name AS ward, c.name AS category,
        (SELECT MIN(p.next_due) FROM maintenance_plans p WHERE p.equipment_id = e.id) AS next_due FROM equipment e
        JOIN wards w ON w.id = e.ward_id JOIN categories c ON c.id = e.category_id';

    public function __construct(private readonly App $app)
    {
    }

    public function index(): Response
    {
        $app = $this->app;
        $filters = [];
        foreach (['ward', 'category', 'status', 'q'] as $key) {
            $filters[$key] = $app->str($key, true);
        }
        $where = [];
        $params = [];
        $scope = Auth::wardScope($app->user);
        if ($scope !== null) {
            $where[] = 'e.ward_id = ?';
            $params[] = $scope;
        } elseif (ctype_digit($filters['ward'])) {
            $where[] = 'e.ward_id = ?';
            $params[] = $filters['ward'];
        }
        if (ctype_digit($filters['category'])) {
            $where[] = 'e.category_id = ?';
            $params[] = $filters['category'];
        }
        if (isset(self::STATUSES[$filters['status']])) {
            $where[] = 'e.status = ?';
            $params[] = $filters['status'];
        }
        if ($filters['q'] !== '') {
            $like = '%' . addcslashes($filters['q'], '%_\\') . '%';
            $where[] = "(e.serial_number LIKE ? ESCAPE '\\' OR e.asset_number LIKE ? ESCAPE '\\' OR e.name LIKE ? ESCAPE '\\')";
            array_push($params, $like, $like, $like);
        }
        $sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = (int)$app->db->value('SELECT COUNT(*) FROM equipment e' . $sql, $params);
        $pages = max(1, (int)ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, (int)$app->str('page', true)));
        $items = $app->db->all(self::SELECT . $sql . ' ORDER BY e.name, e.asset_number LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $params);

        $items = array_map(fn($i) => $i + ['due_state' => $i['next_due'] && $i['status'] !== 'retired' ? $app->maintenance->state($i['next_due']) : 'ok'], $items);

        return $app->view('equipment/index.twig', $this->lists() + [
            'items' => $items, 'filters' => $filters, 'total' => $total, 'page' => $page, 'pages' => $pages,
            'query' => http_build_query(array_filter($filters, static fn($v) => $v !== '')),
        ]);
    }

    public function show(string $id): Response
    {
        $item = $this->find((int)$id);
        return $this->app->view('equipment/show.twig', $this->lists() + [
            'item' => $item,
            'plans' => $this->plans($item),
            'contracts' => Auth::can($this->app->user, 'contracts.view') ? $this->app->contracts->all((int)$item['id']) : [],
            'contract_types' => \App\Contracts::TYPES,
            'contract_states' => \App\Contracts::STATES,
            'records' => $this->records($item['id']),
            'types' => Maintenance::TYPES,
            'results' => Maintenance::RESULTS,
            'parts' => $this->app->db->all('SELECT p.* FROM parts p JOIN part_models m ON m.part_id = p.id
                WHERE p.active = 1 AND m.make = ? AND m.model = ? ORDER BY p.name', [$item['make'], $item['model']]),
            'history' => $this->app->db->all('SELECT h.*, u.name AS user_name FROM equipment_history h
                JOIN users u ON u.id = h.user_id WHERE h.equipment_id = ? ORDER BY h.id DESC', [$item['id']]),
        ]);
    }

    /** One entry per type, with null where no interval is set. */
    private function plans(array $item): array
    {
        $plans = array_fill_keys(array_keys(Maintenance::TYPES), null);
        foreach ($this->app->db->all('SELECT * FROM maintenance_plans WHERE equipment_id = ?', [$item['id']]) as $plan) {
            $plans[$plan['type']] = $plan + ['state' => $item['status'] === 'retired' ? 'ok' : $this->app->maintenance->state($plan['next_due'])];
        }
        return $plans;
    }

    private function records(int $equipmentId): array
    {
        $db = $this->app->db;
        $records = $db->all('SELECT * FROM maintenance_records WHERE equipment_id = ? ORDER BY done_on DESC, id DESC', [$equipmentId]);
        return array_map(static fn($r) => $r + ['parts' => $db->all('SELECT p.name, m.quantity FROM maintenance_parts m
            JOIN parts p ON p.id = m.part_id WHERE m.record_id = ? ORDER BY p.name', [$r['id']])], $records);
    }

    public function create(): Response
    {
        return $this->form(null, ['status' => 'in_service']);
    }

    public function edit(string $id): Response
    {
        $item = $this->find((int)$id);
        return $this->form($item, $item);
    }

    public function store(): Response
    {
        $db = $this->app->db;
        $data = $this->fields() + [
            'ward_id' => (int)$this->app->str('ward_id'),
            'status' => $this->app->str('status'),
        ];
        $errors = $this->validate($data, null);
        if (!$db->one('SELECT 1 FROM wards WHERE id = ?', [$data['ward_id']])) {
            $errors['ward_id'] = 'Choose a ward.';
        }
        if (!isset(self::STATUSES[$data['status']])) {
            $errors['status'] = 'Choose a status.';
        }
        if ($errors) {
            return $this->form(null, $data, $errors);
        }
        $id = $db->transaction(function () use ($db, $data) {
            $id = $db->insert('equipment', $data);
            $ward = $db->value('SELECT name FROM wards WHERE id = ?', [$data['ward_id']]);
            $this->history($id, 'registered', "Registered in $ward, " . self::STATUSES[$data['status']]);
            $this->app->audit('create', 'equipment', $id, App::diff([], $data));
            return $id;
        });
        return $this->app->redirect("/equipment/$id", 'Equipment added.');
    }

    /** Ward and status are changed only by transfer() and status(), so history is never skipped. */
    public function update(string $id): Response
    {
        $item = $this->find((int)$id);
        $data = $this->fields();
        $errors = $this->validate($data, $item['id']);
        if ($errors) {
            return $this->form($item, $data + $item, $errors);
        }
        $changes = App::diff($item, $data);
        if ($changes) {
            $this->app->db->transaction(function () use ($item, $data, $changes) {
                $this->app->db->update('equipment', $item['id'], $data);
                $this->history($item['id'], 'edited', 'Details edited: ' . str_replace(['category_id', '_'], ['category', ' '], implode(', ', array_keys($changes))));
                $this->app->audit('update', 'equipment', $item['id'], $changes);
            });
        }
        return $this->app->redirect("/equipment/{$item['id']}", 'Saved.');
    }

    public function transfer(string $id): Response
    {
        $item = $this->find((int)$id);
        $ward = $this->app->db->one('SELECT * FROM wards WHERE id = ?', [(int)$this->app->str('ward_id')]);
        if (!$ward || (int)$ward['id'] === (int)$item['ward_id']) {
            return $this->app->redirect("/equipment/{$item['id']}", 'Choose a different ward to transfer to.');
        }
        $this->change($item, ['ward_id' => (int)$ward['id']], 'transfer', "{$item['ward']} → {$ward['name']}");
        return $this->app->redirect("/equipment/{$item['id']}", 'Transferred.');
    }

    public function status(string $id): Response
    {
        $item = $this->find((int)$id);
        $status = $this->app->str('status');
        if (!isset(self::STATUSES[$status]) || $status === $item['status']) {
            return $this->app->redirect("/equipment/{$item['id']}", 'Choose a different status.');
        }
        // Retiring (or un-retiring) is a register decision, not a condition update.
        if (($status === 'retired' || $item['status'] === 'retired') && !Auth::can($this->app->user, 'equipment.manage')) {
            throw new HttpError(403, 'Only Admin or Store keeper can retire or restore equipment.');
        }
        $this->change($item, ['status' => $status], 'status', self::STATUSES[$item['status']] . ' → ' . self::STATUSES[$status]);
        return $this->app->redirect("/equipment/{$item['id']}", 'Status updated.');
    }

    private function change(array $item, array $data, string $event, string $detail): void
    {
        $this->app->db->transaction(function () use ($item, $data, $event, $detail) {
            $this->app->db->update('equipment', $item['id'], $data);
            $this->history($item['id'], $event, $detail, mb_substr($this->app->str('note'), 0, 500));
            $this->app->audit($event, 'equipment', $item['id'], App::diff($item, $data));
        });
    }

    private function history(int $id, string $event, string $detail, string $note = ''): void
    {
        $this->app->db->insert('equipment_history', [
            'equipment_id' => $id, 'event' => $event, 'detail' => $detail, 'note' => $note, 'user_id' => $this->app->user['id'],
        ]);
    }

    /** Another ward's item is reported as not found, so its existence isn't revealed. */
    public function find(int $id): array
    {
        $item = $this->app->db->one(self::SELECT . ' WHERE e.id = ?', [$id]);
        $scope = Auth::wardScope($this->app->user);
        if (!$item || ($scope !== null && (int)$item['ward_id'] !== $scope)) {
            throw new HttpError(404, 'Equipment not found.');
        }
        return $item;
    }

    private function fields(): array
    {
        $data = [];
        foreach (['name', 'make', 'model', 'serial_number', 'asset_number'] as $key) {
            $data[$key] = $this->app->str($key);
        }
        $data['category_id'] = (int)$this->app->str('category_id');
        $data['purchase_date'] = $this->app->str('purchase_date') ?: null;
        return $data;
    }

    private function validate(array $data, ?int $id): array
    {
        $errors = [];
        foreach (['name' => 'Name', 'asset_number' => 'Asset number'] as $key => $label) {
            if ($data[$key] === '') {
                $errors[$key] = "$label is required.";
            }
        }
        foreach (['name', 'make', 'model', 'serial_number', 'asset_number'] as $key) {
            if (mb_strlen($data[$key]) > 100) {
                $errors[$key] = 'Use at most 100 characters.';
            }
        }
        if ($this->app->db->one('SELECT 1 FROM equipment WHERE asset_number = ? AND id <> ?', [$data['asset_number'], $id ?? 0])) {
            $errors['asset_number'] = 'Another item already has this asset number.';
        }
        if (!$this->app->db->one('SELECT 1 FROM categories WHERE id = ?', [$data['category_id']])) {
            $errors['category_id'] = 'Choose a category.';
        }
        $date = $data['purchase_date'];
        if ($date !== null) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            $today = (new \DateTimeImmutable('now', new \DateTimeZone($this->app->timezone)))->format('Y-m-d');
            if (!$parsed || $parsed->format('Y-m-d') !== $date || $date > $today) {
                $errors['purchase_date'] = 'Enter a real date, not in the future.';
            }
        }
        return $errors;
    }

    private function form(?array $item, array $values, array $errors = []): Response
    {
        return $this->app->view('equipment/form.twig', $this->lists() + [
            'item' => $item, 'values' => $values, 'errors' => $errors,
        ], $errors ? 422 : 200);
    }

    private function lists(): array
    {
        return [
            'wards' => $this->app->db->all('SELECT * FROM wards ORDER BY name'),
            'categories' => $this->app->db->all('SELECT * FROM categories ORDER BY name'),
        ];
    }
}
