<?php
declare(strict_types=1);

// php tests/run.php  — uses a throwaway SQLite file, never storage/app.sqlite.
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$file = tempnam(sys_get_temp_dir(), 'equ');
$db = new App\Db($file, $root . '/schema.sql');
$app = new App\App($db, $root, '/x');
$passed = $failed = 0;

function check(string $name, bool $ok): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $name . "\n";
}
function get(array &$s, string $path, array $query = []): App\Response
{
    global $app;
    return $app->handle('GET', $path, $query, [], $s);
}
function post(array &$s, string $path, array $data = []): App\Response
{
    global $app;
    return $app->handle('POST', $path, [], $data + ['_csrf' => $s['csrf'] ?? ''], $s);
}
function signIn(string $username, string $password = 'password-123'): array
{
    $s = [];
    get($s, '/login');
    post($s, '/login', compact('username', 'password'));
    return $s;
}

$icu = $db->insert('wards', ['name' => 'ICU']);
$er = $db->insert('wards', ['name' => 'Emergency']);
$cat = $db->insert('categories', ['name' => 'Monitors']);
$hash = password_hash('password-123', PASSWORD_DEFAULT);
foreach (['admin' => null, 'store' => null, 'biomed' => null, 'ward' => $icu] as $role => $ward) {
    $db->insert('users', ['name' => ucfirst($role), 'username' => $role, 'password_hash' => $hash, 'role' => $role, 'ward_id' => $ward]);
}
$item = ['name' => 'Patient monitor', 'category_id' => (string)$cat, 'asset_number' => 'A-1', 'serial_number' => 'SN-100',
    'ward_id' => (string)$icu, 'status' => 'in_service', 'purchase_date' => '2025-01-15'];

$anon = [];
check('signed-out visitors go to login', get($anon, '/')->headers['Location'] === '/x/login');
check('wrong password is refused', empty(signIn('admin', 'nope')['uid']));
$admin = signIn('admin');
$store = signIn('store');
$biomed = signIn('biomed');
$ward = signIn('ward');
check('all four roles can sign in', isset($admin['uid'], $store['uid'], $biomed['uid'], $ward['uid']));
check('POST without a CSRF token is refused', post($admin, '/equipment/new', ['_csrf' => 'bad'] + $item)->status === 403);

check('store keeper adds equipment', post($store, '/equipment/new', $item)->status === 303);
check('duplicate asset number is refused', post($store, '/equipment/new', ['asset_number' => 'a-1'] + $item)->status === 422);
check('future purchase date is refused', post($store, '/equipment/new', ['asset_number' => 'A-9', 'purchase_date' => '2999-01-01'] + $item)->status === 422);
post($store, '/equipment/new', ['asset_number' => 'A-2', 'serial_number' => 'SN-200', 'name' => 'Ventilator', 'ward_id' => (string)$er] + $item);

check('biomed cannot add equipment', get($biomed, '/equipment/new')->status === 403);
check('ward staff cannot add equipment', post($ward, '/equipment/new', $item)->status === 403);
check('ward staff cannot manage users', get($ward, '/users')->status === 403);
check('store keeper cannot read the audit log', get($store, '/audit')->status === 403);

$list = get($ward, '/', ['ward' => (string)$er])->body;
check('ward staff see only their own ward', str_contains($list, 'Patient monitor') && !str_contains($list, 'Ventilator'));
check('another ward\'s item is hidden by URL too', get($ward, '/equipment/2')->status === 404);
$found = get($admin, '/', ['q' => 'SN-200'])->body;
check('search by serial number', str_contains($found, 'Ventilator') && !str_contains($found, 'Patient monitor'));
check('% in a search is literal', str_contains(get($admin, '/', ['q' => '%'])->body, 'No equipment found'));

check('biomed updates status', post($biomed, '/equipment/1/status', ['status' => 'under_repair', 'note' => 'Screen fault'])->status === 303);
check('biomed cannot retire', post($biomed, '/equipment/1/status', ['status' => 'retired'])->status === 403);
check('biomed cannot transfer', post($biomed, '/equipment/1/transfer', ['ward_id' => (string)$er])->status === 403);
post($store, '/equipment/1/transfer', ['ward_id' => (string)$er, 'note' => 'Needed in ER']);
$page = get($admin, '/equipment/1')->body;
check('history keeps registration, status and transfer', str_contains($page, 'Registered in ICU') && str_contains($page, 'Screen fault') && str_contains($page, 'ICU → Emergency'));
check('transferred item leaves the old ward\'s view', get($ward, '/equipment/1')->status === 404);
post($store, '/equipment/1/edit', ['ward_id' => (string)$icu, 'status' => 'retired', 'make' => 'Acme'] + $item);
$row = $db->one('SELECT * FROM equipment WHERE id = 1');
check('edit cannot change ward or status', (int)$row['ward_id'] === $er && $row['status'] === 'under_repair' && $row['make'] === 'Acme');
check('changes are audited with who', (int)$db->value("SELECT COUNT(*) FROM audit_log WHERE entity = 'equipment' AND user_id IS NOT NULL") === 5);

check('every page renders for admin', array_reduce(['/', '/equipment/new', '/equipment/1/edit', '/users', '/users/new', '/users/1', '/settings', '/audit', '/password'],
    fn($ok, $p) => $ok && get($admin, $p)->status === 200, true));
check('ward user needs a ward', post($admin, '/users/new', ['name' => 'N', 'username' => 'newuser', 'role' => 'ward', 'password' => 'password-123'])->status === 422);
check('duplicate username is refused', post($admin, '/users/new', ['name' => 'N', 'username' => 'ADMIN', 'role' => 'store', 'password' => 'password-123'])->status === 422);
check('users can be added without an email', post($admin, '/users/new', ['name' => 'A', 'username' => 'user.a', 'role' => 'store', 'password' => 'password-123'])->status === 303
    && post($admin, '/users/new', ['name' => 'B', 'username' => 'user.b', 'role' => 'store', 'password' => 'password-123'])->status === 303);
check('admin cannot demote themselves', post($admin, '/users/1', ['name' => 'Admin', 'username' => 'admin', 'role' => 'store', 'active' => '1'])->status === 422);
post($admin, '/users/2', ['name' => 'Store', 'username' => 'store', 'role' => 'store']);
check('deactivation signs the user out at once', get($store, '/')->status === 303);

$later = time() + App\App::IDLE_TIMEOUT + 1;
check('idle session is signed out', $app->handle('GET', '/', [], [], $admin, $later)->status === 303);
for ($i = 0; $i < 5; $i++) {
    signIn('biomed', 'wrong');
}
check('account locks after 5 failures', empty(signIn('biomed')['uid']));

// ---- Phase 2: spare parts
$admin = signIn('admin');
post($admin, '/users/2', ['name' => 'Store', 'username' => 'store', 'role' => 'store', 'active' => '1']);
$store = signIn('store');
$db->update('users', 3, ['locked_until' => null]);
$biomed = signIn('biomed');
$ward = signIn('ward');
$db->update('equipment', 1, ['make' => 'Acme', 'model' => 'M1']);
$db->update('equipment', 2, ['make' => 'Other', 'model' => 'V9']);
$qty = fn() => (int)$db->value('SELECT quantity FROM parts WHERE id = 1');
$part = ['name' => 'SpO2 sensor', 'part_number' => 'P-1', 'min_quantity' => '3', 'opening' => '5', 'models' => ["acme\tm1", "made\tup"]];

check('biomed and ward cannot add parts', post($biomed, '/parts/new', $part)->status === 403 && post($ward, '/parts/new', $part)->status === 403);
check('store keeper adds a part with opening stock', post($store, '/parts/new', $part)->status === 303 && $qty() === 5);
check('only known models are linked', $db->all('SELECT make, model FROM part_models') === [['make' => 'Acme', 'model' => 'M1']]);
check('duplicate part number is refused', post($store, '/parts/new', ['part_number' => 'p-1'] + $part)->status === 422);
check('negative minimum is refused', post($store, '/parts/new', ['part_number' => 'P-2', 'min_quantity' => '-1'] + $part)->status === 422);
post($store, '/parts/1/receipt', ['quantity' => '4']);
check('receipt adds stock', $qty() === 9);
post($store, '/parts/1/issue', ['quantity' => '2', 'ward_id' => (string)$icu]);
check('issue removes stock', $qty() === 7);
post($store, '/parts/1/issue', ['quantity' => '100', 'ward_id' => (string)$icu]);
post($store, '/parts/1/issue', ['quantity' => '-2', 'ward_id' => (string)$icu]);
post($store, '/parts/1/receipt', ['quantity' => '1.5']);
check('over-issue, negative and fractional quantities change nothing', $qty() === 7);
post($biomed, '/parts/1/use', ['quantity' => '1', 'equipment_id' => '2']);
check('use on an incompatible model is refused', $qty() === 7);
post($biomed, '/parts/1/use', ['quantity' => '1', 'equipment_id' => '1']);
check('biomed records use', $qty() === 6);
check('biomed cannot receive, issue or adjust', post($biomed, '/parts/1/receipt', ['quantity' => '1'])->status === 403
    && post($biomed, '/parts/1/adjustment', ['quantity' => '1', 'note' => 'x'])->status === 403);
check('ward staff cannot record use', post($ward, '/parts/1/use', ['quantity' => '1', 'equipment_id' => '1'])->status === 403);
post($store, '/parts/1/adjustment', ['quantity' => '2']);
check('adjustment needs a reason', $qty() === 6);
post($store, '/parts/1/adjustment', ['quantity' => '2', 'note' => 'Stock count']);
check('adjustment sets the counted stock', $qty() === 2);
check('movements add up to the stock', (int)$db->value('SELECT SUM(change) FROM part_movements WHERE part_id = 1') === $qty());
check('low stock is flagged', str_contains(get($store, '/parts')->body, 'below minimum stock') && str_contains(get($store, '/parts', ['low' => '1'])->body, 'SpO2 sensor'));
check('search by equipment model', str_contains(get($ward, '/parts', ['q' => 'Acme M1'])->body, 'SpO2 sensor'));
check('ward staff see stock but no history or forms', ($b = get($ward, '/parts/1')->body) && str_contains($b, 'In stock') && !str_contains($b, 'Stock movements') && !str_contains($b, '/parts/1/receipt'));
check('equipment page lists compatible parts', str_contains(get($admin, '/equipment/1')->body, 'SpO2 sensor'));
check('part pages render', get($store, '/parts/new')->status === 200 && get($store, '/parts/1/edit')->status === 200 && get($biomed, '/parts/1')->status === 200);
post($store, '/parts/1/edit', ['name' => 'SpO2 sensor', 'part_number' => 'P-1', 'min_quantity' => '3', 'quantity' => '999']);
check('editing cannot change quantity; discontinued is hidden from ward', $qty() === 2 && get($ward, '/parts/1')->status === 404);

// ---- Phase 3: maintenance and calibration
$db->exec('DELETE FROM part_movements');
$db->update('parts', 1, ['active' => 1, 'quantity' => 4]);
$db->update('equipment', 1, ['ward_id' => $icu]);
$admin = signIn('admin'); $store = signIn('store'); $biomed = signIn('biomed'); $ward = signIn('ward');
$today = $app->maintenance->today();
$day = fn(string $shift) => (new DateTimeImmutable($today))->modify($shift)->format('Y-m-d');
$due = fn(int $e = 1, string $t = 'service') => $db->value('SELECT next_due FROM maintenance_plans WHERE equipment_id = ? AND type = ?', [$e, $t]);
$job = ['type' => 'service', 'done_on' => $today, 'performed_by' => 'Biomed', 'result' => 'passed', 'work' => 'Annual service', 'next_due' => ''];

check('month ends are clamped', App\Maintenance::addMonths('2027-01-31', 1) === '2027-02-28' && App\Maintenance::addMonths('2027-11-30', 3) === '2028-02-29');
check('store and ward cannot schedule or record', post($store, '/equipment/1/schedule', ['type' => 'service', 'interval_months' => '6'])->status === 403
    && post($ward, '/equipment/1/maintenance', $job)->status === 403);
post($biomed, '/equipment/1/schedule', ['type' => 'service', 'interval_months' => '6', 'next_due' => $day('-1 day')]);
post($biomed, '/equipment/1/schedule', ['type' => 'calibration', 'interval_months' => '12', 'next_due' => $day('+14 days')]);
post($biomed, '/equipment/2/schedule', ['type' => 'service', 'interval_months' => '12', 'next_due' => $day('+15 days')]);
check('yesterday is overdue, day 14 is due, day 15 is not', $app->maintenance->counts(null) === ['overdue' => 1, 'due' => 1]);
check('bad interval is refused', post($biomed, '/equipment/1/schedule', ['type' => 'service', 'interval_months' => '0']) && $due() === $day('-1 day'));
check('engineers are reminded, store keeper is not', str_contains(get($biomed, '/')->body, '1 overdue, 1 due soon') && !str_contains(get($store, '/')->body, '1 overdue'));
check('ward sees only its own ward\'s due dates', ($b = get($ward, '/maintenance')->body) && str_contains($b, 'Patient monitor') && !str_contains($b, 'Ventilator'));
foreach (['admin' => $admin, 'store' => $store, 'biomed' => $biomed, 'ward' => $ward] as $role => $session) {
    $r = get($session, '/maintenance');
    check("$role can open the maintenance page with reminders listed", $r->status === 200 && str_contains($r->body, 'Patient monitor'));
}
check('calendar shows the due month', str_contains(get($store, '/maintenance', ['month' => substr($day('+15 days'), 0, 7)])->body, 'Service: Ventilator'));

check('parts over stock are refused', post($biomed, '/equipment/1/maintenance', ['parts' => [['id' => '1', 'quantity' => '3'], ['id' => '1', 'quantity' => '2']]] + $job)->status === 422);
check('and nothing is half-saved', $qty() === 4 && (int)$db->value('SELECT COUNT(*) FROM maintenance_records') === 0 && $due() === $day('-1 day'));
check('future date is refused', post($biomed, '/equipment/1/maintenance', ['done_on' => $day('+1 day')] + $job)->status === 422);
check('biomed records work with parts', post($biomed, '/equipment/1/maintenance', ['parts' => [['id' => '1', 'quantity' => '3']]] + $job)->status === 303);
check('parts leave stock and the next date rolls on', $qty() === 1 && $due() === App\Maintenance::addMonths($today, 6));
post($biomed, '/equipment/1/maintenance', ['done_on' => $day('-2 years'), 'work' => 'Old job'] + $job);
check('back-filled history does not move the schedule', $due() === App\Maintenance::addMonths($today, 6));
post($admin, '/equipment/1/maintenance', ['next_due' => $day('+40 days')] + $job);
check('a chosen next date is kept', $due() === $day('+40 days'));
check('record shows on the equipment page', ($b = get($ward, '/equipment/1')->body) && str_contains($b, '3 × SpO2 sensor') && !str_contains($b, 'Save schedule'));
post($admin, '/settings/reminders', ['reminder_days' => '60']);
check('reminder window is adjustable', $app->maintenance->counts(null)['due'] === 3);
$db->update('equipment', 2, ['status' => 'retired']);
check('retired equipment drops off and cannot be recorded', $app->maintenance->counts(null)['due'] === 2 && get($biomed, '/equipment/2/maintenance')->status === 403);
post($biomed, '/equipment/1/schedule', ['type' => 'calibration', 'remove' => '1']);
check('schedule can be removed', $due(1, 'calibration') === false);
check('maintenance pages render', get($biomed, '/equipment/1/maintenance', ['type' => 'calibration'])->status === 200 && get($admin, '/settings')->status === 200 && get($admin, '/audit')->status === 200);

// ---- Phase 4: warranties and service contracts
$admin = signIn('admin'); $store = signIn('store'); $biomed = signIn('biomed'); $ward = signIn('ward');
$deal = ['type' => 'warranty', 'vendor' => 'MedTech Ltd', 'reference' => 'W-1', 'start_date' => $day('-1 year'), 'expiry_date' => $day('+60 days'), 'cost' => '1500.50', 'notes' => '', 'equipment_id' => '1'];
$counts = fn() => $app->contracts->counts();

check('store and ward cannot add contracts', post($store, '/contracts/new', $deal)->status === 403 && post($ward, '/contracts/new', $deal)->status === 403);
check('ward staff cannot see contracts', get($ward, '/contracts')->status === 403 && !str_contains(get($ward, '/equipment/1')->body, 'Warranty and contracts'));
check('expiry before start is refused', post($biomed, '/contracts/new', ['expiry_date' => $day('-2 years')] + $deal)->status === 422);
check('badly written cost is refused', post($biomed, '/contracts/new', ['cost' => '1,500'] + $deal)->status === 422);
check('biomed adds a warranty for an item', post($biomed, '/contracts/new', $deal)->status === 303
    && (int)$db->value('SELECT cost_cents FROM contracts WHERE id = 1') === 150050 && (int)$db->value('SELECT COUNT(*) FROM contract_equipment') === 1);
check('day 60 counts as expiring', $counts() === ['expired' => 0, 'expiring' => 1]);
post($admin, '/contracts/new', ['vendor' => 'Later Co', 'expiry_date' => $day('+61 days'), 'cost' => ''] + $deal);
post($admin, '/contracts/new', ['vendor' => 'Today Co', 'expiry_date' => $today] + $deal);
post($admin, '/contracts/new', ['vendor' => 'Old Co', 'type' => 'service', 'expiry_date' => $day('-1 day')] + $deal);
check('day 61 is active, today still valid, yesterday expired', $counts() === ['expired' => 1, 'expiring' => 2]);
check('admin and engineers are alerted, store keeper is not', str_contains(get($admin, '/')->body, '1 expired, 2 expiring soon')
    && str_contains(get($biomed, '/')->body, '1 expired, 2 expiring soon') && !str_contains(get($store, '/')->body, 'expiring soon'));
post($biomed, '/contracts/4/edit', ['closed' => '1', 'expiry_date' => $day('-1 day')] + $deal);
check('closing a renewed contract stops its alert', $counts()['expired'] === 0);
post($biomed, '/contracts/1/add', ['equipment_id' => '2']);
post($biomed, '/contracts/1/add', ['equipment_id' => '2']);
check('one contract covers several items, once each', (int)$db->value('SELECT COUNT(*) FROM contract_equipment WHERE contract_id = 1') === 2);
post($biomed, '/contracts/1/remove', ['equipment_id' => '2']);
check('equipment can be removed', (int)$db->value('SELECT COUNT(*) FROM contract_equipment WHERE contract_id = 1') === 1);
check('store keeper sees details but no editing', ($b = get($store, '/contracts/1')->body) && str_contains($b, '1,500.50') && !str_contains($b, '/contracts/1/edit') && !str_contains($b, '/contracts/1/add'));
post($admin, '/settings/reminders', ['reminder_days' => '14', 'contract_reminder_days' => '90']);
check('both reminder periods are adjustable', $app->maintenance->reminderDays() === 14 && $app->contracts->reminderDays() === 90 && $counts()['expiring'] === 3);

// every page, every role: it must render or be refused, never crash
$pages = ['/', '/password', '/equipment/new', '/equipment/1', '/equipment/1/edit', '/equipment/1/maintenance', '/maintenance', '/contracts', '/contracts/new',
    '/contracts/1', '/contracts/1/edit', '/parts', '/parts/new', '/parts/1', '/parts/1/edit', '/users', '/users/new', '/users/1', '/settings', '/audit'];
foreach (['admin' => $admin, 'store' => $store, 'biomed' => $biomed, 'ward' => $ward] as $role => $session) {
    $bad = [];
    foreach ($pages as $p) {
        try {
            $status = get($session, $p)->status;
            if (!in_array($status, $role === 'admin' ? [200] : [200, 403, 404], true)) {
                $bad[] = "$p $status";
            }
        } catch (Throwable $e) {
            $bad[] = "$p " . $e->getMessage();
        }
    }
    check("every page is safe for $role " . implode('; ', $bad), $bad === []);
}

// regression: scripts in <body> get re-run by htmx page swaps and break the menus
$html = get($admin, '/')->body;
check('no scripts inside <body>', !str_contains(substr($html, strpos($html, '<body')), '<script'));
check('htmx keeps no page snapshots in the browser', str_contains($html, '"historyCacheSize":0'));

array_map('unlink', glob($file . '*') ?: []);
echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
