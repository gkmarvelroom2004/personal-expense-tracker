<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';

function e(?string $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function redirect(string $url): never { header('Location: ' . $url); exit; }
function csrf_token(): string {
    if (empty($_SESSION['_csrf'])) $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['_csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">'; }
function verify_csrf(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['_csrf'] ?? '';
        if (!is_string($token) || !hash_equals($_SESSION['_csrf'] ?? '', $token)) {
            http_response_code(419); exit('Your session token expired. Please go back, refresh, and try again.');
        }
    }
}
function flash(string $type, string $message): void { $_SESSION['_flash'] = ['type'=>$type, 'message'=>$message]; }
function get_flash(): ?array { $f = $_SESSION['_flash'] ?? null; unset($_SESSION['_flash']); return $f; }
function user(): ?array { return $_SESSION['user'] ?? null; }
function require_login(): void { if (!user()) { flash('warning', 'Please sign in to continue.'); redirect('index.php?page=login'); } }
function money(float|string|null $amount): string { return 'ETB ' . number_format((float)$amount, 2); }
function valid_date(string $date): bool {
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}
function current_balance(int $uid): float {
    $s = db()->prepare("SELECT COALESCE(SUM(CASE WHEN type IN ('income','deposit') THEN amount ELSE -amount END),0) FROM transactions WHERE user_id=?");
    $s->execute([$uid]); return (float)$s->fetchColumn();
}
function categories(int $uid, ?string $type = null): array {
    if ($type) { $s=db()->prepare('SELECT * FROM categories WHERE user_id=? AND type=? ORDER BY name'); $s->execute([$uid,$type]); }
    else { $s=db()->prepare('SELECT * FROM categories WHERE user_id=? ORDER BY type,name'); $s->execute([$uid]); }
    return $s->fetchAll();
}
function seed_categories(int $uid): void {
    $defaults = [
        'income'=>['Salary','Freelance','Business','Gift','Interest','Other income'],
        'expense'=>['Food & groceries','Transport','Education','Housing','Utilities','Health','Shopping','Entertainment','Family','Other expense'],
        'deposit'=>['Savings deposit','Bank deposit','Mobile wallet deposit','Other deposit'],
        'withdrawal'=>['Cash withdrawal','Savings withdrawal','Other withdrawal']
    ];
    $s=db()->prepare('INSERT IGNORE INTO categories(user_id,name,type) VALUES(?,?,?)');
    foreach($defaults as $type=>$names) foreach($names as $name) $s->execute([$uid,$name,$type]);
}
function period_dates(string $period, string $from, string $to): array {
    $today = new DateTimeImmutable('today');
    switch($period) {
        case 'daily': $from=$today->format('Y-m-d'); $to=$from; break;
        case 'weekly': $from=$today->modify('monday this week')->format('Y-m-d'); $to=$today->modify('sunday this week')->format('Y-m-d'); break;
        case 'monthly': $from=$today->modify('first day of this month')->format('Y-m-d'); $to=$today->modify('last day of this month')->format('Y-m-d'); break;
        case 'yearly': $from=$today->setDate((int)$today->format('Y'),1,1)->format('Y-m-d'); $to=$today->setDate((int)$today->format('Y'),12,31)->format('Y-m-d'); break;
        case 'custom':
            if (!valid_date($from) || !valid_date($to) || $from>$to) { $from=$today->modify('first day of this month')->format('Y-m-d'); $to=$today->format('Y-m-d'); }
            break;
        default: $period='monthly'; $from=$today->modify('first day of this month')->format('Y-m-d'); $to=$today->format('Y-m-d');
    }
    return [$period,$from,$to];
}
function page_url(array $params=[]): string {
    $base = $_GET; foreach($params as $k=>$v) { if($v===null) unset($base[$k]); else $base[$k]=$v; }
    return 'index.php?' . http_build_query($base);
}
