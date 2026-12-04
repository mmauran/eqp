<?php
declare(strict_types=1);

namespace App\Controllers;

use App\App;
use App\Contracts;
use App\HttpError;
use App\Maintenance;
use App\Response;

final class ContractController
{
    public function __construct(private readonly App $app)
    {
    }

    public function index(): Response
    {
        $groups = array_fill_keys(array_keys(Contracts::STATES), []);
        foreach ($this->app->contracts->all() as $contract) {
            $groups[$contract['state']][] = $contract;
        }
        return $this->app->view('contracts/index.twig', [
            'groups' => $groups, 'states' => Contracts::STATES, 'types' => Contracts::TYPES,
            'reminder_days' => $this->app->contracts->reminderDays(),
        ]);
    }

    public function show(string $id): Response
    {
        $contract = $this->find((int)$id);
        return $this->app->view('contracts/show.twig', [
            'contract' => $contract + ['state' => $this->app->contracts->state($contract)],
            'states' => Contracts::STATES, 'types' => Contracts::TYPES,
            'covered' => $this->app->db->all('SELECT e.id, e.name, e.asset_number, w.name AS ward FROM contract_equipment x
                JOIN equipment e ON e.id = x.equipment_id JOIN wards w ON w.id = e.ward_id WHERE x.contract_id = ? ORDER BY e.name, e.asset_number', [$contract['id']]),
            'others' => $this->app->db->all("SELECT id, name, asset_number FROM equipment WHERE status <> 'retired'
                AND id NOT IN (SELECT equipment_id FROM contract_equipment WHERE contract_id = ?) ORDER BY name, asset_number", [$contract['id']]),
        ]);
    }

    public function form(?string $id = null): Response
    {
        if ($id !== null) {
            $contract = $this->find((int)$id);
            return $this->render($contract, $contract + ['cost' => $contract['cost_cents'] === null ? '' : number_format($contract['cost_cents'] / 100, 2, '.', '')]);
        }
        return $this->render(null, ['type' => 'warranty', 'closed' => 0], $this->equipment((int)$this->app->str('equipment', true)));
    }

    public function save(?string $id = null): Response
    {
        $app = $this->app;
        $db = $app->db;
        $contract = $id === null ? null : $this->find((int)$id);
        $item = $contract ? null : $this->equipment((int)$app->str('equipment_id'));
        $values = [];
        foreach (['type', 'vendor', 'reference', 'start_date', 'expiry_date', 'cost', 'notes'] as $key) {
            $values[$key] = $app->str($key);
        }
        $values['closed'] = $contract && $app->str('closed') === '1' ? 1 : 0;

        $errors = [];
        if (!isset(Contracts::TYPES[$values['type']])) {
            $errors['type'] = 'Choose warranty or service contract.';
        }
        if ($values['vendor'] === '' || mb_strlen($values['vendor']) > 100) {
            $errors['vendor'] = 'Enter the vendor (up to 100 characters).';
        }
        if (mb_strlen($values['reference']) > 100) {
            $errors['reference'] = 'Use at most 100 characters.';
        }
        foreach (['start_date' => 'start', 'expiry_date' => 'expiry'] as $key => $label) {
            if (!Maintenance::isDate($values[$key])) {
                $errors[$key] = "Enter the $label date.";
            }
        }
        if (!isset($errors['start_date']) && !isset($errors['expiry_date']) && $values['expiry_date'] < $values['start_date']) {
            $errors['expiry_date'] = 'Expiry cannot be before the start date.';
        }
        if ($values['cost'] !== '' && !preg_match('/^\d{1,10}(\.\d{1,2})?$/', $values['cost'])) {
            $errors['cost'] = 'Enter an amount such as 1500 or 1500.50, without commas.';
        }
        if (mb_strlen($values['notes']) > 2000) {
            $errors['notes'] = 'Use at most 2000 characters.';
        }
        if ($errors) {
            return $this->render($contract, $values + ($contract ?? []), $item, $errors);
        }

        $data = $values;
        unset($data['cost']);
        $data['cost_cents'] = $values['cost'] === '' ? null : (int)round((float)$values['cost'] * 100);
        $contractId = $db->transaction(function () use ($app, $db, $contract, $data, $item) {
            if ($contract === null) {
                $contractId = $db->insert('contracts', $data);
                $app->audit('create', 'contract', $contractId, App::diff([], $data));
                if ($item) {
                    $this->link($contractId, (int)$item['id']);
                }
                return $contractId;
            }
            $changes = App::diff($contract, $data);
            if ($changes) {
                $db->update('contracts', $contract['id'], $data);
                $app->audit('update', 'contract', $contract['id'], $changes);
            }
            return (int)$contract['id'];
        });
        return $app->redirect("/contracts/$contractId", 'Saved.');
    }

    /** Add or remove one covered item. */
    public function cover(string $id, string $action): Response
    {
        $contract = $this->find((int)$id);
        $back = "/contracts/{$contract['id']}";
        $item = $this->equipment((int)$this->app->str('equipment_id'));
        if (!$item) {
            return $this->app->redirect($back, 'Choose equipment.');
        }
        $this->app->db->transaction(function () use ($contract, $item, $action) {
            $linked = (bool)$this->app->db->one('SELECT 1 FROM contract_equipment WHERE contract_id = ? AND equipment_id = ?', [$contract['id'], $item['id']]);
            if ($action === 'add' && !$linked) {
                $this->link((int)$contract['id'], (int)$item['id']);
            } elseif ($action === 'remove' && $linked) {
                $this->app->db->exec('DELETE FROM contract_equipment WHERE contract_id = ? AND equipment_id = ?', [$contract['id'], $item['id']]);
                $this->app->audit('remove_equipment', 'contract', (int)$contract['id'], ['equipment' => [$item['asset_number'], null]]);
            }
        });
        return $this->app->redirect($back, 'Saved.');
    }

    private function link(int $contractId, int $equipmentId): void
    {
        $this->app->db->insert('contract_equipment', ['contract_id' => $contractId, 'equipment_id' => $equipmentId]);
        $asset = $this->app->db->value('SELECT asset_number FROM equipment WHERE id = ?', [$equipmentId]);
        $this->app->audit('add_equipment', 'contract', $contractId, ['equipment' => [null, $asset]]);
    }

    private function equipment(int $id): ?array
    {
        return $this->app->db->one('SELECT id, name, asset_number FROM equipment WHERE id = ?', [$id]);
    }

    private function find(int $id): array
    {
        return $this->app->db->one('SELECT * FROM contracts WHERE id = ?', [$id]) ?? throw new HttpError(404, 'Contract not found.');
    }

    private function render(?array $contract, array $values, ?array $item = null, array $errors = []): Response
    {
        return $this->app->view('contracts/form.twig', [
            'contract' => $contract, 'values' => $values, 'item' => $item, 'errors' => $errors, 'types' => Contracts::TYPES,
        ], $errors ? 422 : 200);
    }
}
