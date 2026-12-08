<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
require_once dirname(__DIR__, 2) . '/gateways/sevenbytetosla/lib/Support.php';
require_once dirname(__DIR__, 2) . '/gateways/sevenbytetosla/lib/Payments.php';

function sevenbytetosla_admin_config()
{
    return array(
        'name' => 'TOSLA Payment Module v1.0', 'description' => 'Payment reporting, configuration and transaction management by 7byte.dev',
        'version' => '1.0.0', 'author' => '7byte.dev', 'language' => 'english',
        'fields' => array(
            'credential_admin_ids' => array('FriendlyName' => 'Credential Manager Admin IDs', 'Type' => 'text', 'Size' => '50', 'Description' => 'Comma-separated WHMCS admin IDs allowed to change credentials, environment, and gateway configuration.'),
            'refund_admin_ids' => array('FriendlyName' => 'Refund Manager Admin IDs', 'Type' => 'text', 'Size' => '50', 'Description' => 'Comma-separated WHMCS admin IDs allowed to cancel or refund payments.'),
        ),
    );
}

function sevenbytetosla_admin_activate()
{
    try {
        sevenbytetosla_install_schema();
        $capsule = 'WHMCS\\Database\\Capsule';
        foreach (array('test_mode' => '1', 'live_enabled' => '0', 'installment_count' => '1', 'commission_rates' => '{}') as $key => $value) {
            if (!$capsule::table(sevenbytetosla_table('settings'))->where('setting_key', $key)->exists()) {
                $capsule::table(sevenbytetosla_table('settings'))->insert(array('setting_key' => $key, 'setting_value' => $value, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
            }
        }
        return array('status' => 'success', 'description' => 'TOSLA Payment Module activated. Test mode is enabled; live charging is disabled.');
    } catch (Throwable $e) { return array('status' => 'error', 'description' => $e->getMessage()); }
}

function sevenbytetosla_admin_deactivate() { return array('status' => 'success', 'description' => 'Module deactivated. Financial records were preserved.'); }

function sevenbytetosla_admin_output($vars)
{
    sevenbytetosla_install_schema();
    $lang = sevenbytetosla_admin_language();
    $strings = sevenbytetosla_admin_strings($lang);
    $action = isset($_REQUEST['action']) ? preg_replace('/[^a-z_]/', '', $_REQUEST['action']) : 'dashboard';
    $message = ''; $messageType = 'info';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (function_exists('check_token')) { check_token('WHMCS.admin.default'); }
        $postAction = isset($_POST['form_action']) ? $_POST['form_action'] : '';
        try {
            if ($postAction === 'settings') {
                sevenbytetosla_require_admin_capability(isset($vars['credential_admin_ids']) ? $vars['credential_admin_ids'] : '', 'credential');
                $cid = trim(isset($_POST['client_id']) ? $_POST['client_id'] : '');
                $user = trim(isset($_POST['api_user']) ? $_POST['api_user'] : '');
                $pass = trim(isset($_POST['api_pass']) ? $_POST['api_pass'] : '');
                if ($cid !== '') { if (!ctype_digit($cid)) { throw new RuntimeException('Client ID must be numeric'); } sevenbytetosla_save_setting('client_id', $cid); }
                if ($user !== '') { sevenbytetosla_save_setting('api_user', $user); }
                if ($pass !== '') { sevenbytetosla_save_setting('api_pass', sevenbytetosla_encrypt($pass)); }
                $ic = (int) (isset($_POST['installment_count']) ? $_POST['installment_count'] : 1);
                sevenbytetosla_save_setting('installment_count', (string) (in_array($ic, array(1, 2, 3, 6, 9, 12), true) ? $ic : 1));
                $rates = array();
                foreach (array(2, 3, 6, 9, 12) as $n) { $value = isset($_POST['commission'][$n]) ? trim($_POST['commission'][$n]) : '0'; if (!preg_match('/^\d{1,3}(\.\d{1,4})?$/', $value) || (float) $value > 100) { throw new RuntimeException('Commission rate must be between 0 and 100'); } $rates[$n] = $value; }
                sevenbytetosla_save_setting('commission_rates', json_encode($rates));
                $live = isset($_POST['enable_live']) && $_POST['enable_live'] === '1';
                sevenbytetosla_save_setting('test_mode', $live ? '0' : '1');
                sevenbytetosla_save_setting('live_enabled', $live ? '1' : '0');
                $message = $live ? $strings['live_enabled'] : $strings['saved']; $messageType = $live ? 'warn' : 'ok';
            } elseif ($postAction === 'reverse') {
                sevenbytetosla_require_admin_capability(isset($vars['refund_admin_ids']) ? $vars['refund_admin_ids'] : '', 'refund');
                $message = sevenbytetosla_reverse(); $action = 'transactions';
            }
        } catch (Throwable $e) { $message = $e->getMessage(); $messageType = 'warn'; }
    }

    echo sevenbytetosla_admin_styles();
    echo '<div class="tsl">';
    $envRaw = sevenbytetosla_setting('test_mode', '1') === '1' ? 'test' : (sevenbytetosla_setting('live_enabled', '0') === '1' ? 'live' : 'disabled');
    $badge = $envRaw === 'test' ? '<span class="tsl-badge tsl-badge-sandbox">Test</span>' : ($envRaw === 'live' ? '<span class="tsl-badge tsl-badge-live">Live</span>' : '<span class="tsl-badge tsl-badge-disabled">Disabled</span>');
    $logo = '<svg class="tsl-logo" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" aria-label="7byte.dev"><defs><linearGradient id="tsl7g" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#22d3ee"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs><rect width="32" height="32" rx="7" fill="#0d0e12"/><rect x="1" y="1" width="30" height="30" rx="6" fill="none" stroke="#23262f"/><text x="16.5" y="23.5" text-anchor="middle" font-family="&#39;JetBrains Mono&#39;,ui-monospace,&#39;DejaVu Sans Mono&#39;,monospace" font-weight="700" font-size="22" fill="url(#tsl7g)">7</text></svg>';
    echo '<div class="tsl-head">' . $logo . '<div><div class="tsl-title">TOSLA Payment Module</div><div class="tsl-sub">v1.0 &middot; 7byte.dev</div></div>' . $badge . '</div>';
    if ($message !== '') { echo '<div class="tsl-alert tsl-alert-' . $messageType . '">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>'; }
    $base = htmlspecialchars($vars['modulelink'], ENT_QUOTES, 'UTF-8');
    $cur = in_array($action, array('settings', 'transactions', 'detail'), true) ? ($action === 'detail' ? 'transactions' : $action) : 'dashboard';
    $tabs = array('dashboard' => $strings['dashboard'], 'settings' => $strings['settings'], 'transactions' => $strings['transactions']);
    echo '<div class="tsl-tabs">';
    foreach ($tabs as $k => $label) { echo '<a class="tsl-tab' . ($cur === $k ? ' on' : '') . '" href="' . $base . '&action=' . $k . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>'; }
    echo '</div>';

    if ($action === 'settings') {
        if (sevenbytetosla_admin_has_capability(isset($vars['credential_admin_ids']) ? $vars['credential_admin_ids'] : '')) { sevenbytetosla_render_settings($strings); }
        else { echo '<div class="tsl-alert tsl-alert-danger">Credential manager permission is required.</div>'; }
    } elseif ($action === 'transactions') { sevenbytetosla_render_transactions($strings, $base); }
    elseif ($action === 'detail') { sevenbytetosla_render_detail($strings, isset($_GET['id']) ? (int) $_GET['id'] : 0, $base); }
    else { sevenbytetosla_render_dashboard($strings); }
    echo '</div>';
}

function sevenbytetosla_admin_has_capability($configuredIds)
{
    $adminId = isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : 0;
    $capsule = 'WHMCS\\Database\\Capsule';
    $roleId = (int) $capsule::table('tbladmins')->where('id', $adminId)->value('roleid');
    if ($roleId === 1) { return true; }
    $allowed = array_filter(array_map('intval', explode(',', (string) $configuredIds)));
    return in_array($adminId, $allowed, true);
}

function sevenbytetosla_require_admin_capability($configuredIds, $capability)
{
    if (!sevenbytetosla_admin_has_capability($configuredIds)) { throw new RuntimeException('This admin account is not authorized for ' . $capability . ' actions'); }
}

function sevenbytetosla_save_setting($key, $value)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytetosla_table('settings');
    $capsule::table($table)->updateOrInsert(array('setting_key' => $key), array('setting_value' => $value, 'updated_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s')));
}

function sevenbytetosla_admin_language()
{
    $language = isset($_SESSION['adminlang']) ? strtolower((string) $_SESSION['adminlang']) : 'en';
    if (substr($language,0,2)==='tr' || strpos($language,'turk')===0) { return 'tr'; }
    if (substr($language,0,2)==='de' || strpos($language,'german')===0) { return 'de'; }
    return 'en';
}
function sevenbytetosla_admin_strings($lang)
{
    $data = array(
        'en' => array('dashboard'=>'Dashboard','settings'=>'Gateway Settings','transactions'=>'Transaction History','environment'=>'Environment','saved'=>'Settings saved.','live_enabled'=>'Live mode enabled. Verify your TOSLA credentials and that the callback URL is reachable before accepting payments.','volume'=>'Successful payment volume','count'=>'Successful transactions','pending'=>'Pending payments','commission'=>'Estimated merchant commission','installments'=>'Instalments (TRY only)','transaction'=>'Order (orderId)','client'=>'Client','invoice'=>'Invoice','amount'=>'Invoice amount','paid'=>'Collected','status'=>'Status','date'=>'Date','empty'=>'No transactions found.','notice'=>'Payments settle on the TOSLA 3-D callback. Set your TOSLA callback/result URL to the address shown below and keep it publicly reachable over HTTPS.','client_id'=>'Client ID','api_user'=>'API User','api_pass'=>'API Pass (leave blank to keep saved)','save'=>'Save'),
        'tr' => array('dashboard'=>'Ana Sayfa','settings'=>'Ödeme Ayarları','transactions'=>'Ödeme Geçmişi','environment'=>'Ortam','saved'=>'Ayarlar kaydedildi.','live_enabled'=>'Canlı mod açıldı. Canlı tahsilattan önce TOSLA bilgilerinizi ve callback adresinin erişilebilirliğini doğrulayın.','volume'=>'Başarılı ödeme hacmi','count'=>'Başarılı işlem','pending'=>'Bekleyen ödeme','commission'=>'Tahmini üye işyeri komisyonu','installments'=>'Taksit (yalnızca TL)','transaction'=>'Sipariş (orderId)','client'=>'Müşteri','invoice'=>'Fatura','amount'=>'Fatura tutarı','paid'=>'Tahsil edilen','status'=>'Durum','date'=>'Tarih','empty'=>'İşlem bulunamadı.','notice'=>'Ödemeler TOSLA 3D callback ile tamamlanır. TOSLA callback/sonuç adresini aşağıdaki adrese ayarlayın ve HTTPS üzerinden erişilebilir tutun.','client_id'=>'Müşteri No (Client ID)','api_user'=>'API Kullanıcı','api_pass'=>'API Parola (boş bırakılırsa korunur)','save'=>'Kaydet'),
        'de' => array('dashboard'=>'Übersicht','settings'=>'Gateway-Einstellungen','transactions'=>'Transaktionsverlauf','environment'=>'Umgebung','saved'=>'Einstellungen gespeichert.','live_enabled'=>'Live-Modus aktiviert. TOSLA-Zugangsdaten und Erreichbarkeit der Callback-URL vor Live-Zahlungen prüfen.','volume'=>'Erfolgreiches Zahlungsvolumen','count'=>'Erfolgreiche Transaktionen','pending'=>'Ausstehende Zahlungen','commission'=>'Geschätzte Händlerprovision','installments'=>'Raten (nur TRY)','transaction'=>'Bestellung (orderId)','client'=>'Kunde','invoice'=>'Rechnung','amount'=>'Rechnungsbetrag','paid'=>'Eingezogen','status'=>'Status','date'=>'Datum','empty'=>'Keine Transaktionen gefunden.','notice'=>'Zahlungen werden über den TOSLA-3D-Callback abgeschlossen. Trage deine TOSLA-Callback/Ergebnis-URL auf die unten gezeigte Adresse ein (öffentlich per HTTPS erreichbar).','client_id'=>'Händler-ID (Client ID)','api_user'=>'API-Benutzer','api_pass'=>'API-Passwort (leer lassen, um gespeichertes zu behalten)','save'=>'Speichern'),
    );
    $languageFile = __DIR__ . '/lang/' . ($lang === 'tr' ? 'turkish' : ($lang === 'de' ? 'german' : 'english')) . '.php';
    $moduleLanguage = is_file($languageFile) ? include $languageFile : array();
    return array_merge($data[$lang], is_array($moduleLanguage) ? $moduleLanguage : array());
}

function sevenbytetosla_status_pill($status)
{
    $map = array('paid'=>'ok','refunded'=>'muted','partially_refunded'=>'warn','reconciliation_required'=>'danger','pending_payment'=>'info','failed'=>'danger','processing'=>'info','complete'=>'ok');
    $cls = isset($map[$status]) ? $map[$status] : 'muted';
    $label = ucwords(str_replace('_', ' ', (string) $status));
    return '<span class="tsl-pill tsl-pill-' . $cls . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}

function sevenbytetosla_render_settings($s)
{
    $rates = json_decode(sevenbytetosla_setting('commission_rates', '{}'), true); if (!is_array($rates)) { $rates = array(); }
    $liveOn = sevenbytetosla_setting('live_enabled', '0') === '1';
    $ic = (int) sevenbytetosla_setting('installment_count', '1');
    echo '<div class="tsl-panel"><h2>' . htmlspecialchars($s['settings'], ENT_QUOTES, 'UTF-8') . '</h2>';
    echo '<div class="tsl-alert tsl-alert-warn">' . htmlspecialchars($s['notice'], ENT_QUOTES, 'UTF-8') . '</div>';
    echo '<form method="post" class="tsl-form">';
    if (function_exists('generate_token')) { echo generate_token('form'); }
    echo '<div class="tsl-two"><div class="tsl-field"><label>' . htmlspecialchars($s['client_id'],ENT_QUOTES,'UTF-8') . '</label><input class="tsl-input" type="text" name="client_id" value="' . htmlspecialchars((string) sevenbytetosla_setting('client_id',''),ENT_QUOTES,'UTF-8') . '" autocomplete="off"></div>';
    echo '<div class="tsl-field"><label>' . htmlspecialchars($s['api_user'],ENT_QUOTES,'UTF-8') . '</label><input class="tsl-input" type="text" name="api_user" value="' . htmlspecialchars((string) sevenbytetosla_setting('api_user',''),ENT_QUOTES,'UTF-8') . '" autocomplete="off"></div></div>';
    echo '<div class="tsl-field"><label>' . htmlspecialchars($s['api_pass'],ENT_QUOTES,'UTF-8') . '</label><input class="tsl-input" type="password" name="api_pass" autocomplete="new-password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;"></div>';
    echo '<div class="tsl-field"><label>' . htmlspecialchars($s['installments'],ENT_QUOTES,'UTF-8') . '</label><select class="tsl-input" name="installment_count" style="max-width:200px">';
    foreach (array(1=>'Single payment',2=>'2 instalments',3=>'3 instalments',6=>'6 instalments',9=>'9 instalments',12=>'12 instalments') as $k=>$lbl) { echo '<option value="' . $k . '"' . ($ic===$k?' selected':'') . '>' . $lbl . '</option>'; }
    echo '</select><div class="tsl-inst" style="margin-top:12px">';
    foreach (array(2,3,6,9,12) as $n) { echo '<label><span>' . $n . 'x</span> <input type="number" min="0" max="100" step="0.0001" name="commission[' . $n . ']" value="' . htmlspecialchars(isset($rates[$n])?$rates[$n]:'0',ENT_QUOTES,'UTF-8') . '" aria-label="commission ' . $n . '"> %</label>'; }
    echo '</div><div class="tsl-help">Commission % is an estimate for reporting only; it is never added to the WHMCS invoice.</div></div>';
    echo '<label class="tsl-live"><input type="checkbox" name="enable_live" value="1"' . ($liveOn?' checked':'') . '> <span>I explicitly enable <strong>LIVE</strong> charging (disables test mode). Verify credentials and the callback URL first.</span></label>';
    echo '<div class="tsl-btns"><button class="tsl-btn tsl-btn-primary" type="submit" name="form_action" value="settings">' . htmlspecialchars($s['save'],ENT_QUOTES,'UTF-8') . '</button></div>';
    echo '</form></div>';
    $cbBase = sevenbytetosla_public_origin();
    echo '<div class="tsl-panel"><h3>Callback URL</h3><div class="tsl-urls"><div><span class="tsl-help">TOSLA 3-D result / callback URL (set this in your TOSLA integration)</span><br><code>' . htmlspecialchars($cbBase . '/modules/gateways/sevenbytetosla/callback.php',ENT_QUOTES,'UTF-8') . '</code></div><div style="margin-top:12px"><span class="tsl-help">WHMCS gateway route (equivalent)</span><br><code>' . htmlspecialchars($cbBase . '/modules/gateways/callback/sevenbytetosla.php',ENT_QUOTES,'UTF-8') . '</code></div></div></div>';
}

function sevenbytetosla_render_dashboard($s)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytetosla_table('transactions');
    $successful = $capsule::table($table)->where('status','paid')->get(); $count = count($successful); $volumes = array(); $commissions = array();
    foreach ($successful as $row) { $cur=$row->currency; $volumes[$cur]=(isset($volumes[$cur])?$volumes[$cur]:0)+(float)$row->invoice_amount; $commissions[$cur]=(isset($commissions[$cur])?$commissions[$cur]:0)+(float)$row->merchant_commission; }
    $pending = $capsule::table(sevenbytetosla_table('attempts'))->whereIn('status',array('pending_payment'))->count();
    echo '<div class="tsl-grid">';
    echo '<div class="tsl-card tsl-stat"><div class="k">' . htmlspecialchars($s['count'],ENT_QUOTES,'UTF-8') . '</div><div class="v">' . (int)$count . '</div></div>';
    echo '<div class="tsl-card tsl-stat"><div class="k">' . htmlspecialchars($s['pending'],ENT_QUOTES,'UTF-8') . '</div><div class="v">' . (int)$pending . '</div></div>';
    echo '<div class="tsl-card tsl-stat"><div class="k">' . htmlspecialchars($s['volume'],ENT_QUOTES,'UTF-8') . '</div>';
    if ($volumes) { echo '<div class="rows">'; foreach ($volumes as $c=>$a) { echo '<div><span>' . htmlspecialchars($c,ENT_QUOTES,'UTF-8') . '</span><span class="tsl-num">' . number_format($a,2) . '</span></div>'; } echo '</div>'; } else { echo '<div class="v tsl-dim">&mdash;</div>'; }
    echo '</div>';
    echo '<div class="tsl-card tsl-stat"><div class="k">' . htmlspecialchars($s['commission'],ENT_QUOTES,'UTF-8') . '</div>';
    if (array_filter($commissions)) { echo '<div class="rows">'; foreach ($commissions as $c=>$a) { echo '<div><span>' . htmlspecialchars($c,ENT_QUOTES,'UTF-8') . '</span><span class="tsl-num">' . number_format($a,2) . '</span></div>'; } echo '</div>'; } else { echo '<div class="v tsl-dim">&mdash;</div>'; }
    echo '</div>';
    echo '</div>';
    echo '<div class="tsl-panel"><h2>' . htmlspecialchars($s['transactions'],ENT_QUOTES,'UTF-8') . '</h2>'; sevenbytetosla_transaction_table($s, 5); echo '</div>';
}

function sevenbytetosla_render_transactions($s, $base)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $query = $capsule::table(sevenbytetosla_table('transactions'));
    $search = trim(isset($_GET['search']) ? $_GET['search'] : ''); $status = trim(isset($_GET['status']) ? $_GET['status'] : '');
    $currency = strtoupper(trim(isset($_GET['currency']) ? $_GET['currency'] : '')); $environment = trim(isset($_GET['environment']) ? $_GET['environment'] : '');
    $from = trim(isset($_GET['from']) ? $_GET['from'] : ''); $to = trim(isset($_GET['to']) ? $_GET['to'] : '');
    if ($search !== '') { $query->where(function ($q) use ($search) { $q->where('order_id','like','%' . substr($search,0,64) . '%'); if (ctype_digit($search)) { $q->orWhere('invoice_id',(int)$search)->orWhere('client_id',(int)$search); } }); }
    if ($status !== '' && in_array($status,array('paid','partially_refunded','refunded','reconciliation_required'),true)) { $query->where('status',$status); }
    if (in_array($currency,array('TRY','USD','EUR','GBP'),true)) { $query->where('currency',$currency); }
    if (in_array($environment,array('test','live'),true)) { $query->where('environment',$environment); }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/',$from)) { $query->whereDate('created_at','>=',$from); }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/',$to)) { $query->whereDate('created_at','<=',$to); }
    $total = $query->count(); $page = max(1,(int)(isset($_GET['page'])?$_GET['page']:1)); $pages = max(1,(int)ceil($total/25)); $page=min($page,$pages);
    $sortKey = isset($_GET['sort']) ? $_GET['sort'] : 'created_at'; $sort = in_array($sortKey,array('created_at','invoice_amount','status'),true)?$sortKey:'created_at';
    $rows = $query->orderBy($sort,isset($_GET['direction']) && strtolower($_GET['direction'])==='asc'?'asc':'desc')->offset(($page-1)*25)->limit(25)->get();
    echo '<div class="tsl-panel"><h2>' . htmlspecialchars($s['transactions'],ENT_QUOTES,'UTF-8') . ' <span class="tsl-count">' . (int)$total . '</span></h2>';
    echo '<form method="get" class="tsl-filter"><input type="hidden" name="module" value="sevenbytetosla_admin"><input type="hidden" name="action" value="transactions"><input class="tsl-input" name="search" value="' . htmlspecialchars($search,ENT_QUOTES,'UTF-8') . '" placeholder="Order, invoice, or client ID"><select class="tsl-input" name="status"><option value="">All statuses</option>';
    foreach (array('paid','partially_refunded','refunded','reconciliation_required') as $opt) { echo '<option' . ($status===$opt?' selected':'') . '>' . $opt . '</option>'; }
    echo '</select><select class="tsl-input" name="currency"><option value="">All currencies</option>';
    foreach (array('TRY','USD','EUR','GBP') as $opt) { echo '<option' . ($currency===$opt?' selected':'') . '>' . $opt . '</option>'; }
    echo '</select><select class="tsl-input" name="environment"><option value="">All environments</option><option value="test"' . ($environment==='test'?' selected':'') . '>Test</option><option value="live"' . ($environment==='live'?' selected':'') . '>Live</option></select><input class="tsl-input" type="date" name="from" value="' . htmlspecialchars($from,ENT_QUOTES,'UTF-8') . '"><input class="tsl-input" type="date" name="to" value="' . htmlspecialchars($to,ENT_QUOTES,'UTF-8') . '"><button class="tsl-btn tsl-btn-ghost">Filter</button></form>';
    sevenbytetosla_render_rows($s,$rows,$base);
    if ($pages > 1) {
        echo '<div class="tsl-pager">';
        for ($i=1;$i<=$pages;$i++){ $url=$base.'&action=transactions&page='.$i.'&search='.rawurlencode($search).'&status='.rawurlencode($status).'&currency='.rawurlencode($currency).'&environment='.rawurlencode($environment).'&from='.rawurlencode($from).'&to='.rawurlencode($to); echo '<a' . ($i===$page?' class="on"':'') . ' href="' . htmlspecialchars($url,ENT_QUOTES,'UTF-8') . '">' . $i . '</a>'; }
        echo '</div>';
    }
    echo '<div class="tsl-alert tsl-alert-info" style="margin-top:16px">Use the native WHMCS invoice transaction refund action to refund via TOSLA.</div>';
    echo '</div>';
}

function sevenbytetosla_transaction_table($s, $limit)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $rows = $capsule::table(sevenbytetosla_table('transactions'))->orderBy('id','desc')->limit($limit)->get();
    sevenbytetosla_render_rows($s,$rows,'addonmodules.php?module=sevenbytetosla_admin');
}

function sevenbytetosla_render_rows($s,$rows,$base)
{
    echo '<div class="tsl-scroll"><table class="tsl-table"><thead><tr><th>' . htmlspecialchars($s['transaction'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['client'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['invoice'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['amount'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['paid'],ENT_QUOTES,'UTF-8') . '</th><th>Instalment / env</th><th>' . htmlspecialchars($s['status'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['date'],ENT_QUOTES,'UTF-8') . '</th></tr></thead><tbody>';
    if (count($rows) === 0) { echo '<tr><td colspan="8"><div class="tsl-empty">' . htmlspecialchars($s['empty'],ENT_QUOTES,'UTF-8') . '</div></td></tr>'; }
    foreach ($rows as $row) {
        $total = $row->total_amount !== null ? number_format((float)$row->total_amount,2) : '&mdash;';
        echo '<tr><td><a class="tsl-link tsl-mono" href="' . htmlspecialchars($base . '&action=detail&id=' . (int)$row->id,ENT_QUOTES,'UTF-8') . '">' . htmlspecialchars($row->order_id,ENT_QUOTES,'UTF-8') . '</a></td>'
            . '<td><a class="tsl-link" href="clientssummary.php?userid=' . (int)$row->client_id . '">#' . (int)$row->client_id . '</a></td>'
            . '<td><a class="tsl-link" href="invoices.php?action=edit&id=' . (int)$row->invoice_id . '">#' . (int)$row->invoice_id . '</a></td>'
            . '<td class="tsl-num">' . htmlspecialchars($row->currency,ENT_QUOTES,'UTF-8') . ' ' . number_format((float)$row->invoice_amount,2) . '</td>'
            . '<td class="tsl-num">' . htmlspecialchars($row->currency,ENT_QUOTES,'UTF-8') . ' ' . $total . '</td>'
            . '<td>' . (int)$row->installment . 'x &middot; ' . htmlspecialchars($row->environment,ENT_QUOTES,'UTF-8') . '</td>'
            . '<td>' . sevenbytetosla_status_pill($row->status) . '</td>'
            . '<td class="tsl-dim">' . htmlspecialchars($row->created_at,ENT_QUOTES,'UTF-8') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function sevenbytetosla_render_detail($s,$id,$base)
{
    $capsule='WHMCS\\Database\\Capsule'; $row=$capsule::table(sevenbytetosla_table('transactions'))->where('id',$id)->first();
    if (!$row) { echo '<div class="tsl-alert tsl-alert-warn">Transaction not found.</div>'; return; }
    $c = htmlspecialchars($row->currency,ENT_QUOTES,'UTF-8');
    echo '<div class="tsl-panel"><div class="tsl-detail-head"><div><div class="tsl-help">Order (orderId)</div><div class="tsl-mono tsl-detail-id">' . htmlspecialchars($row->order_id,ENT_QUOTES,'UTF-8') . '</div></div>' . sevenbytetosla_status_pill($row->status) . '</div>';
    echo '<p><a class="tsl-link" href="' . htmlspecialchars($base.'&action=transactions',ENT_QUOTES,'UTF-8') . '">&larr; Back to history</a></p>';
    echo '<dl class="tsl-dl">'
        . '<dt>Invoice</dt><dd><a class="tsl-link" href="invoices.php?action=edit&id=' . (int)$row->invoice_id . '">#' . (int)$row->invoice_id . '</a></dd>'
        . '<dt>Client</dt><dd><a class="tsl-link" href="clientssummary.php?userid=' . (int)$row->client_id . '">#' . (int)$row->client_id . '</a></dd>'
        . '<dt>Invoice settlement</dt><dd class="tsl-num">' . $c . ' ' . htmlspecialchars($row->invoice_amount,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Collected by TOSLA</dt><dd class="tsl-num">' . $c . ' ' . htmlspecialchars($row->total_amount !== null ? $row->total_amount : '-',ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Estimated commission</dt><dd class="tsl-num">' . $c . ' ' . htmlspecialchars($row->merchant_commission,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Bank response code</dt><dd>' . htmlspecialchars($row->bank_response_code !== null ? $row->bank_response_code : '-',ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>TOSLA transaction id</dt><dd class="tsl-mono">' . htmlspecialchars($row->transaction_id !== null ? $row->transaction_id : '-',ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Instalment</dt><dd>' . (int)$row->installment . 'x</dd>'
        . '<dt>Environment</dt><dd>' . htmlspecialchars($row->environment,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Created</dt><dd class="tsl-dim">' . htmlspecialchars($row->created_at,ENT_QUOTES,'UTF-8') . '</dd>'
        . '</dl></div>';
    $reversals=$capsule::table(sevenbytetosla_table('reversals'))->where('transaction_row_id',$id)->orderBy('id')->get();
    echo '<div class="tsl-panel"><h3>Reversals</h3><div class="tsl-scroll"><table class="tsl-table"><thead><tr><th>Operation</th><th>Provider amount</th><th>WHMCS amount</th><th>Status</th><th>Admin</th><th>Reference</th><th>Reason</th><th>Date</th></tr></thead><tbody>';
    if (!count($reversals)) { echo '<tr><td colspan="8"><div class="tsl-empty">None</div></td></tr>'; }
    foreach($reversals as $rev){ echo '<tr><td>'.htmlspecialchars($rev->operation,ENT_QUOTES,'UTF-8').'</td><td class="tsl-num">'.htmlspecialchars($rev->currency,ENT_QUOTES,'UTF-8').' '.htmlspecialchars($rev->amount,ENT_QUOTES,'UTF-8').'</td><td class="tsl-num">'.htmlspecialchars($rev->currency,ENT_QUOTES,'UTF-8').' '.htmlspecialchars($rev->ledger_amount,ENT_QUOTES,'UTF-8').'</td><td>'.sevenbytetosla_status_pill($rev->status).'</td><td>'.(int)$rev->admin_id.'</td><td class="tsl-mono">'.htmlspecialchars(substr($rev->provider_reference ? $rev->provider_reference : $rev->request_ref,0,10).'…',ENT_QUOTES,'UTF-8').'</td><td>'.htmlspecialchars($rev->reason,ENT_QUOTES,'UTF-8').'</td><td class="tsl-dim">'.htmlspecialchars($rev->created_at,ENT_QUOTES,'UTF-8').'</td></tr>'; }
    echo '</tbody></table></div></div>';
}

function sevenbytetosla_reverse()
{
    throw new RuntimeException('Addon initiated reversals are disabled. Use the native WHMCS invoice transaction refund action.');
}

function sevenbytetosla_admin_styles()
{
    return <<<'CSS'
<style>
@import url('https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@700&display=swap');
.tsl{--tsl-cyan:#0ea5c6;--tsl-violet:#6a5be0;--tsl-ink:#0f1b2d;--tsl-muted:#64748b;--tsl-line:#e6ecf3;--tsl-surface:#fff;--tsl-bg:#f6f9fc;--tsl-ok:#0f8a66;--tsl-okbg:#e6f6ef;--tsl-warn:#9a6a04;--tsl-warnbg:#fbf2d8;--tsl-danger:#d62a4d;--tsl-dangerbg:#fde7ec;--tsl-info:#1366d6;--tsl-infobg:#e8f1fd;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,Helvetica,Arial,sans-serif;color:var(--tsl-ink);line-height:1.45;max-width:1180px}
.tsl *{box-sizing:border-box}
.tsl a{text-decoration:none}
.tsl-head{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin:2px 0 20px}
.tsl-logo{width:44px;height:44px;border-radius:10px;flex:none;box-shadow:0 10px 22px -10px rgba(37,99,235,.6);display:block}
.tsl-title{font-size:21px;font-weight:800;line-height:1.1}
.tsl-sub{font-size:12.5px;color:var(--tsl-muted);margin-top:2px}
.tsl-badge{margin-left:auto;font-size:11.5px;font-weight:700;letter-spacing:.09em;padding:7px 14px;border-radius:999px;text-transform:uppercase}
.tsl-badge-sandbox{color:var(--tsl-warn);background:var(--tsl-warnbg)}
.tsl-badge-live{color:#fff;background:var(--tsl-danger);box-shadow:0 8px 18px -8px var(--tsl-danger)}
.tsl-badge-disabled{color:var(--tsl-muted);background:#eef2f7}
.tsl-tabs{display:flex;gap:6px;border-bottom:1px solid var(--tsl-line);margin-bottom:22px;flex-wrap:wrap}
.tsl-tab{padding:10px 18px;border-radius:10px 10px 0 0;color:var(--tsl-muted);font-weight:600;font-size:14px;border:1px solid transparent;border-bottom:none;position:relative;top:1px}
.tsl-tab:hover{color:var(--tsl-ink);background:#fff}
.tsl-tab.on{color:var(--tsl-cyan);background:var(--tsl-surface);border-color:var(--tsl-line);box-shadow:inset 0 -3px 0 var(--tsl-cyan)}
.tsl-alert{border-radius:12px;padding:12px 16px;margin-bottom:18px;font-size:14px;border:1px solid}
.tsl-alert-info{background:var(--tsl-infobg);border-color:#cfe0fb;color:#0d4ea6}
.tsl-alert-ok{background:var(--tsl-okbg);border-color:#bfe8d6;color:#0b6e51}
.tsl-alert-warn{background:var(--tsl-warnbg);border-color:#efdfab;color:#86600a}
.tsl-alert-danger{background:var(--tsl-dangerbg);border-color:#f6ccd6;color:#a11733}
.tsl-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:22px}
.tsl-card{background:var(--tsl-surface);border:1px solid var(--tsl-line);border-radius:16px;padding:16px 18px;box-shadow:0 14px 34px -26px rgba(20,48,92,.5)}
.tsl-stat .k{font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--tsl-muted)}
.tsl-stat .v{font-size:30px;font-weight:800;margin-top:7px;line-height:1;letter-spacing:-.01em}
.tsl-stat .rows{margin-top:9px;font-size:13.5px}
.tsl-stat .rows div{display:flex;justify-content:space-between;gap:12px;padding:4px 0;border-top:1px dashed var(--tsl-line)}
.tsl-stat .rows div:first-child{border-top:none}
.tsl-panel{background:var(--tsl-surface);border:1px solid var(--tsl-line);border-radius:16px;padding:20px 22px;box-shadow:0 14px 34px -26px rgba(20,48,92,.5);margin-bottom:20px}
.tsl-panel h2,.tsl-panel h3{margin:0 0 16px;font-size:16px;font-weight:700}
.tsl-count{display:inline-block;font-size:12px;font-weight:700;color:var(--tsl-cyan);background:var(--tsl-infobg);border-radius:999px;padding:2px 10px;vertical-align:middle;margin-left:6px}
.tsl-scroll{overflow-x:auto}
.tsl-table{width:100%;border-collapse:separate;border-spacing:0;font-size:13.5px;min-width:620px}
.tsl-table th{text-align:left;font-size:10.5px;letter-spacing:.06em;text-transform:uppercase;color:var(--tsl-muted);font-weight:700;padding:9px 12px;border-bottom:1px solid var(--tsl-line);white-space:nowrap}
.tsl-table td{padding:11px 12px;border-bottom:1px solid var(--tsl-line);vertical-align:middle}
.tsl-table tbody tr:last-child td{border-bottom:none}
.tsl-table tbody tr:hover{background:var(--tsl-bg)}
.tsl-num{font-variant-numeric:tabular-nums;white-space:nowrap}
.tsl-mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12.5px}
.tsl-dim{color:var(--tsl-muted)}
.tsl-pill{display:inline-block;font-size:11px;font-weight:700;padding:3px 10px;border-radius:999px;white-space:nowrap}
.tsl-pill-ok{color:var(--tsl-ok);background:var(--tsl-okbg)}
.tsl-pill-warn{color:var(--tsl-warn);background:var(--tsl-warnbg)}
.tsl-pill-danger{color:var(--tsl-danger);background:var(--tsl-dangerbg)}
.tsl-pill-info{color:var(--tsl-info);background:var(--tsl-infobg)}
.tsl-pill-muted{color:var(--tsl-muted);background:#eef2f7}
.tsl-empty{text-align:center;color:var(--tsl-muted);padding:26px 10px;font-size:14px}
.tsl-form label{font-weight:600;font-size:13px;display:block;margin-bottom:7px}
.tsl-field{margin-bottom:17px}
.tsl-two{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.tsl-input{width:100%;max-width:440px;border:1px solid var(--tsl-line);border-radius:10px;padding:9px 12px;font-size:14px;background:#fff;color:var(--tsl-ink)}
.tsl-input:focus{outline:none;border-color:var(--tsl-cyan);box-shadow:0 0 0 3px rgba(14,165,198,.16)}
.tsl-help{color:var(--tsl-muted);font-size:12px;margin-top:5px;font-weight:400}
.tsl-inst{display:flex;flex-wrap:wrap;gap:10px}
.tsl-inst label{display:flex;align-items:center;gap:7px;border:1px solid var(--tsl-line);border-radius:11px;padding:8px 12px;font-weight:600;font-size:13px;background:#fff;margin:0}
.tsl-inst input[type=number]{width:72px;border:1px solid var(--tsl-line);border-radius:8px;padding:4px 8px;font-size:13px}
.tsl-live{display:flex;align-items:flex-start;gap:10px;border:1px solid #f6ccd6;background:var(--tsl-dangerbg);border-radius:12px;padding:13px 15px;margin:4px 0 18px;font-weight:500;color:#7a1024;font-size:13.5px}
.tsl-live input{margin-top:3px}
.tsl-btns{display:flex;gap:10px;flex-wrap:wrap}
.tsl-btn{display:inline-flex;align-items:center;gap:8px;border:none;border-radius:11px;padding:10px 20px;font-weight:700;font-size:14px;cursor:pointer}
.tsl-btn-primary{background:linear-gradient(135deg,var(--tsl-cyan),var(--tsl-violet));color:#fff;box-shadow:0 12px 26px -12px var(--tsl-violet)}
.tsl-btn-primary:hover{filter:brightness(1.05)}
.tsl-btn-ghost{background:#fff;border:1px solid var(--tsl-line);color:var(--tsl-ink)}
.tsl-btn-ghost:hover{border-color:var(--tsl-cyan);color:var(--tsl-cyan)}
.tsl-urls code{display:inline-block;background:var(--tsl-bg);border:1px solid var(--tsl-line);border-radius:8px;padding:5px 10px;font-size:12.5px;word-break:break-all;margin-top:3px}
.tsl-filter{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:18px}
.tsl-filter .tsl-input{max-width:210px}
.tsl-pager{display:flex;gap:6px;flex-wrap:wrap;margin-top:16px}
.tsl-pager a{border:1px solid var(--tsl-line);border-radius:9px;padding:6px 12px;color:var(--tsl-ink);font-size:13px;font-weight:600}
.tsl-pager a:hover{border-color:var(--tsl-cyan);color:var(--tsl-cyan)}
.tsl-pager a.on{background:var(--tsl-cyan);color:#fff;border-color:var(--tsl-cyan)}
.tsl-link{color:var(--tsl-cyan);font-weight:600}
.tsl-link:hover{text-decoration:underline}
.tsl-detail-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:10px}
.tsl-detail-id{font-size:18px;font-weight:700;margin-top:3px;word-break:break-all}
.tsl-dl{display:grid;grid-template-columns:230px 1fr;gap:0;margin:0}
.tsl-dl dt{color:var(--tsl-muted);font-size:13px;padding:9px 0;border-bottom:1px solid var(--tsl-line);font-weight:600}
.tsl-dl dd{margin:0;padding:9px 0;border-bottom:1px solid var(--tsl-line);font-size:14px}
.tsl-dl dt:last-of-type,.tsl-dl dd:last-of-type{border-bottom:none}
@media(max-width:1100px){.tsl-grid{grid-template-columns:repeat(2,1fr)}}
@media(max-width:620px){.tsl-grid{grid-template-columns:1fr}.tsl-two{grid-template-columns:1fr}.tsl-dl{grid-template-columns:1fr}.tsl-dl dt{border-bottom:none;padding-bottom:0}.tsl-dl dd{padding-top:2px}}
</style>
CSS;
}
