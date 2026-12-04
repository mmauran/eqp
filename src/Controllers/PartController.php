<?php
declare(strict_types=1);

namespace App\Controllers;

use App\App;
use App\Auth;
use App\HttpError;
use App\Response;
use App\Stock;

/** Spare parts stock. */
final class PartController
{
    public const MOVEMENTS = ['receipt' => 'Receipt', 'issue' => 'Issue', 'use' => 'Used', 'adjustment' => 'Adjustment'];
    private const MAX = 1_000_000;

    public function __construct(private readonly App $app)
    {
    }

    public function index(): Response
    {
        $q = $this->app->str('q', true);
        $low = $this->app->str('low', true) === '1';
        $where = [];
        $params = [];
        // Discontinued parts stay listed for stock managers while any are left or when searched for.
        if (!Auth::can($this->app->user, 'parts.manage')) {
            $where[] = 'p.active = 1';
        } elseif ($q === '') {
            $where[] = '(p.active = 1 OR p.quantity > 0)';
        }
        if ($low) {
            $where[] = 'p.active = 1 AND p.quantity < p.min_quantity';
        }
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = "(p.name LIKE ? ESCAPE '\\' OR p.part_number LIKE ? ESCAPE '\\' OR EXISTS
                (SELECT 1 FROM part_models m WHERE m.part_id = p.id AND (m.make || ' ' || m.model) LIKE ? ESCAPE '\\'))";
            array_push($params, $like, $like, $like);
        }
        $parts = $this->app->db->all('SELECT p.* FROM parts p' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY p.name, p.part_number', $params);
        return $this->app->view('parts/index.twig', ['parts' => $parts, 'q' => $q, 'low' => $low]);
    }

    public function show(string $id): Response
    {
        $part = $this->find((int)$id);
        $db = $this->app->db;
        $canUse = Auth::can($this->app->user, 'parts.use');
        return $this->app->view('parts/show.twig', [
            'part' => $part,
            'models' => $db->all('SELECT make, model FROM part_models WHERE part_id = ? ORDER BY make, model', [$part['id']]),
            'wards' => $db->all('SELECT * FROM wards ORDER BY name'),
            'equipment' => $canUse ? $this->usableOn($part['id']) : [],
            // Ward staff don't get the history: it names equipment and wards other than their own.
            'movements' => $canUse ? $db->all('SELECT m.*, u.name AS user_name, w.name AS ward, e.asset_number, e.name AS equipment_name
                FROM part_movements m JOIN users u ON u.id = m.user_id LEFT JOIN wards w ON w.id = m.ward_id
                LEFT JOIN equipment e ON e.id = m.equipment_id WHERE m.part_id = ? ORDER BY m.id DESC LIMIT 100', [$part['id']]) : [],
            'types' => self::MOVEMENTS,
        ]);
    }

    public function form(?string $id = null): Response
    {
        $part = $id === null ? null : $this->find((int)$id);
        $selected = $part ? array_map(self::key(...), $this->app->db->all('SELECT make, model FROM part_models WHERE part_id = ?', [$part['id']])) : [];
        return $this->renderForm($part, $part ?? ['min_quantity' => 0, 'active' => 1], $selected);
    }

    public function save(?string $id = null): Response
    {
        $app = $this->app;
        $db = $app->db;
        $part = $id === null ? null : $this->find((int)$id);
        $data = [
            'name' => $app->str('name'),
            'part_number' => $app->str('part_number'),
            'location' => $app->str('location'),
            'min_quantity' => $app->str('min_quantity'),
            'active' => $part === null || $app->str('active') === '1' ? 1 : 0,
        ];
        $opening = $part === null ? ($app->str('opening') ?: '0') : '0';

        $errors = [];
        foreach (['name' => 'Name', 'part_number' => 'Part number'] as $key => $label) {
            if ($data[$key] === '') {
                $errors[$key] = "$label is required.";
            }
        }
        foreach (['name', 'part_number', 'location'] as $key) {
            if (mb_strlen($data[$key]) > 100) {
                $errors[$key] = 'Use at most 100 characters.';
            }
        }
        if ($db->one('SELECT 1 FROM parts WHERE part_number = ? AND id <> ?', [$data['part_number'], $part['id'] ?? 0])) {
            $errors['part_number'] = 'Another part already has this number.';
        }
        if (self::number($data['min_quantity']) === null) {
            $errors['min_quantity'] = 'Enter a whole number, 0 or more.';
        }
        if (self::number($opening) === null) {
            $errors['opening'] = 'Enter a whole number, 0 or more.';
        }

        // Only accept models that exist in the register or were already linked to this part.
        $known = [];
        foreach ($this->models($part['id'] ?? 0) as $m) {
            $known[self::key($m)] = $m;
        }
        $chosen = array_values(array_filter((array)($app->post['models'] ?? []), static fn($k) => is_string($k) && isset($known[$k])));
        if ($errors) {
            return $this->renderForm($part, $data + ['opening' => $opening] + ($part ?? []), $chosen, $errors);
        }
        $data['min_quantity'] = (int)$data['min_quantity'];

        $partId = $db->transaction(function () use ($app, $db, $part, $data, $opening, $chosen, $known) {
            $changes = App::diff($part ?? [], $data);
            if ($part === null) {
                $partId = $db->insert('parts', $data + ['quantity' => (int)$opening]);
            } else {
                $partId = (int)$part['id'];
                $db->update('parts', $partId, $data);
            }
            $before = array_map(self::key(...), $db->all('SELECT make, model FROM part_models WHERE part_id = ?', [$partId]));
            $db->exec('DELETE FROM part_models WHERE part_id = ?', [$partId]);
            foreach ($chosen as $key) {
                $db->insert('part_models', ['part_id' => $partId] + $known[$key]);
            }
            sort($before);
            sort($chosen);
            if ($before !== $chosen) {
                $changes['compatible_models'] = [implode(', ', array_map(self::label(...), $before)), implode(', ', array_map(self::label(...), $chosen))];
            }
            if ($changes) {
                $app->audit($part === null ? 'create' : 'update', 'part', $partId, $changes);
            }
            if ((int)$opening > 0) {
                Stock::apply($app, $partId, 'adjustment', (int)$opening, (int)$opening, null, null, 'Opening stock');
            }
            return $partId;
        });
        return $app->redirect("/parts/$partId", 'Saved.');
    }

    /** Receipt, issue and use take a quantity; adjustment takes the counted stock. */
    public function move(string $id, string $type): Response
    {
        $app = $this->app;
        $db = $app->db;
        $part = $this->find((int)$id);
        $back = "/parts/{$part['id']}";
        $number = self::number($app->str('quantity'));
        $note = mb_substr($app->str('note'), 0, 500);
        if ($number === null || ($type !== 'adjustment' && $number === 0)) {
            return $app->redirect($back, 'Enter a whole number' . ($type === 'adjustment' ? ', 0 or more.' : ' above 0.'));
        }
        if ($type === 'adjustment' && $note === '') {
            return $app->redirect($back, 'Give a reason for the adjustment.');
        }

        $wardId = null;
        if ($type === 'issue') {
            $wardId = (int)$app->str('ward_id');
            if (!$db->one('SELECT 1 FROM wards WHERE id = ?', [$wardId])) {
                return $app->redirect($back, 'Choose the ward the parts go to.');
            }
        }
        $equipmentId = null;
        if ($type === 'use') {
            $equipmentId = (int)$app->str('equipment_id');
            if (!in_array($equipmentId, array_column($this->usableOn($part['id']), 'id'), true)) {
                return $app->redirect($back, 'Choose the equipment the part was used on.');
            }
        }

        $message = $db->transaction(function () use ($db, $part, $type, $number, $wardId, $equipmentId, $note) {
            $current = (int)$db->value('SELECT quantity FROM parts WHERE id = ?', [$part['id']]);
            $change = match ($type) {
                'receipt' => $number,
                'issue', 'use' => -$number,
                'adjustment' => $number - $current,
            };
            $balance = $current + $change;
            if ($balance < 0) {
                return "Only $current in stock.";
            }
            if ($balance > self::MAX) {
                return 'That is more than the stock limit.';
            }
            if ($change === 0) {
                return 'The count matches the recorded stock; nothing changed.';
            }
            Stock::apply($this->app, $part['id'], $type, $change, $balance, $wardId, $equipmentId, $note);
            return "Recorded. $balance now in stock.";
        });
        return $app->redirect($back, $message);
    }

    /** Equipment a part can be used on: matching models, or any item if none are listed. */
    private function usableOn(int $partId): array
    {
        $linked = $this->app->db->value('SELECT COUNT(*) FROM part_models WHERE part_id = ?', [$partId]) > 0;
        return $this->app->db->all("SELECT e.id, e.name, e.asset_number, w.name AS ward FROM equipment e
            JOIN wards w ON w.id = e.ward_id WHERE e.status <> 'retired'"
            . ($linked ? ' AND EXISTS (SELECT 1 FROM part_models m WHERE m.part_id = ? AND m.make = e.make AND m.model = e.model)' : '')
            . ' ORDER BY e.name, e.asset_number', $linked ? [$partId] : []);
    }

    /** Models in the register, plus any already linked to the part. */
    private function models(int $partId): array
    {
        return $this->app->db->all("SELECT make, model FROM part_models WHERE part_id = ?
            UNION SELECT make COLLATE NOCASE, model COLLATE NOCASE FROM equipment WHERE model <> ''
            ORDER BY make, model", [$partId]);
    }

    private static function key(array $m): string
    {
        return mb_strtolower($m['make'] . "\t" . $m['model']);
    }

    private static function label(string $key): string
    {
        return trim(str_replace("\t", ' ', $key));
    }

    private static function number(string $value): ?int
    {
        return preg_match('/^\d{1,7}$/', $value) && (int)$value <= self::MAX ? (int)$value : null;
    }

    private function find(int $id): array
    {
        $part = $this->app->db->one('SELECT * FROM parts WHERE id = ?', [$id]);
        if (!$part || (!$part['active'] && !Auth::can($this->app->user, 'parts.manage'))) {
            throw new HttpError(404, 'Part not found.');
        }
        return $part;
    }

    private function renderForm(?array $part, array $values, array $selected, array $errors = []): Response
    {
        $models = array_map(static fn($m) => ['key' => self::key($m), 'label' => trim($m['make'] . ' ' . $m['model'])], $this->models($part['id'] ?? 0));
        return $this->app->view('parts/form.twig', [
            'part' => $part, 'values' => $values, 'models' => $models, 'selected' => $selected, 'errors' => $errors,
        ], $errors ? 422 : 200);
    }
}
