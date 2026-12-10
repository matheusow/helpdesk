<?php
declare(strict_types=1);

/*
 * Help Desk JR - Relatórios (administrador e técnico)
 *
 * Só leitura: esta tela não altera nada no banco.
 * - Filtro por período (7, 30, 90 dias, este mês ou datas livres) e por unidade.
 * - Indicadores: abertos no período, finalizados no período, em aberto agora,
 *   tempo médio de solução.
 * - Gráfico de abertos x finalizados por dia (ou por semana em períodos longos).
 * - Tabelas por unidade, por técnico, por categoria e por situação.
 * - Botão "Baixar planilha" (CSV que abre no Excel) com os chamados do período.
 *
 * "Finalizado" = Resolvido ou Fechado pelo técnico. Chamados recusados pelo
 * supervisor contam à parte e não entram no tempo médio.
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    session_start();
}

if (empty($_SESSION['user']['id'])) {
    header('Location: /app/views/auth/login.php');
    exit;
}

require_once '/home1/spgvt567/private_helpdesk/database.php';

// Permissão: administrador ou técnico ativo (perfil lido do banco)
$permStmt = $pdo->prepare('SELECT role, active FROM users WHERE id = :id LIMIT 1');
$permStmt->execute(['id' => (int) $_SESSION['user']['id']]);
$permUser = $permStmt->fetch(PDO::FETCH_ASSOC);

if (
    !$permUser ||
    (int) $permUser['active'] !== 1 ||
    !in_array($permUser['role'], ['admin', 'technician'], true)
) {
    http_response_code(403);
    exit('Acesso negado.');
}

$role = (string) $permUser['role'];

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function rpStatusLabel(string $status): string
{
    return [
        'open' => 'Aberto',
        'in_progress' => 'Em atendimento',
        'pending' => 'Pendente',
        'pending_approval' => 'Aguardando aprovação',
        'resolved' => 'Resolvido',
        'closed' => 'Fechado',
        'rejected' => 'Recusado'
    ][$status] ?? $status;
}

function rpPriorityLabel(string $priority): string
{
    return ['low' => 'Baixa', 'normal' => 'Normal', 'high' => 'Alta', 'urgent' => 'Urgente'][$priority] ?? $priority;
}

// Minutos em texto curto: "45 min", "3 h 20 min", "2 d 5 h"
function rpDuration(?float $minutes): string
{
    if ($minutes === null) {
        return '—';
    }

    $minutes = (int) round($minutes);

    if ($minutes < 60) {
        return max($minutes, 0) . ' min';
    }

    if ($minutes < 1440) {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        return $hours . ' h' . ($rest ? ' ' . $rest . ' min' : '');
    }

    $days = intdiv($minutes, 1440);
    $hours = intdiv($minutes % 1440, 60);
    return $days . ' d' . ($hours ? ' ' . $hours . ' h' : '');
}

function rpDateBr(string $ymd): string
{
    return date('d/m/Y', strtotime($ymd));
}

// ---------- Filtros ----------

$today = new DateTimeImmutable('today');
$preset = (string) ($_GET['p'] ?? '30');
$presets = ['7' => '7 dias', '30' => '30 dias', '90' => '90 dias', 'month' => 'Este mês', 'custom' => 'Escolher datas'];

if (!isset($presets[$preset])) {
    $preset = '30';
}

$filterError = '';

if ($preset === 'month') {
    $from = $today->modify('first day of this month');
    $to = $today;
} elseif ($preset === 'custom') {
    $from = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($_GET['from'] ?? '')) ?: null;
    $to = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($_GET['to'] ?? '')) ?: null;

    if (!$from || !$to) {
        $filterError = 'Escolha a data inicial e a final.';
    } elseif ($from > $to) {
        $filterError = 'A data inicial é depois da data final.';
    } elseif ($from->diff($to)->days > 366) {
        $filterError = 'Escolha um período de até 1 ano.';
    }

    if ($filterError !== '') {
        $preset = '30';
    }
}

if ($preset !== 'month' && $preset !== 'custom') {
    $to = $today;
    $from = $today->modify('-' . ((int) $preset - 1) . ' days');
}

$fromSql = $from->format('Y-m-d 00:00:00');
$toSql = $to->modify('+1 day')->format('Y-m-d 00:00:00'); // limite exclusivo
$periodDays = $from->diff($to)->days + 1;

// Unidades (ativas e inativas, para relatórios antigos)
$units = $pdo->query('SELECT id, name, active FROM units ORDER BY active DESC, name ASC')->fetchAll(PDO::FETCH_ASSOC);
$unitsById = [];
foreach ($units as $unit) {
    $unitsById[(int) $unit['id']] = $unit;
}

$unitId = filter_var($_GET['unit'] ?? null, FILTER_VALIDATE_INT) ?: 0;
if ($unitId && !isset($unitsById[$unitId])) {
    $unitId = 0;
}

/*
 * Monta o trecho de período + unidade com nomes de parâmetro únicos
 * ($p vira prefixo), porque o PDO não aceita repetir o mesmo nome.
 */
function rpWhere(string $column, string $p, string $fromSql, string $toSql, int $unitId, bool $withPeriod = true): array
{
    $sql = [];
    $params = [];

    if ($withPeriod) {
        $sql[] = "$column >= :{$p}_from AND $column < :{$p}_to";
        $params[$p . '_from'] = $fromSql;
        $params[$p . '_to'] = $toSql;
    }

    if ($unitId) {
        $sql[] = "t.unit_id = :{$p}_unit";
        $params[$p . '_unit'] = $unitId;
    }

    return [$sql ? implode(' AND ', $sql) : '1 = 1', $params];
}

$rejectedSql = "EXISTS (SELECT 1 FROM ticket_history hr WHERE hr.ticket_id = t.id AND hr.action = 'rejected')";
$finishedAt = 'COALESCE(t.resolved_at, t.closed_at)';
$finishedSql = "t.status IN ('resolved', 'closed') AND NOT $rejectedSql";
$durationSql = "TIMESTAMPDIFF(MINUTE, t.created_at, $finishedAt)";

// ---------- Exportar planilha (CSV) ----------

if (($_GET['export'] ?? '') === 'csv' && $filterError === '') {
    [$w, $params] = rpWhere('t.created_at', 'ex', $fromSql, $toSql, $unitId);

    $stmt = $pdo->prepare("
        SELECT
            t.id, t.created_at, t.subject, t.status, t.priority,
            $finishedAt AS finished_at,
            CASE WHEN $finishedSql THEN $durationSql ELSE NULL END AS minutes,
            $rejectedSql AS was_rejected,
            un.name AS unit_name,
            c.name AS category_name,
            req.name AS requester_name,
            tech.name AS tech_name
        FROM tickets t
        INNER JOIN units un ON un.id = t.unit_id
        INNER JOIN categories c ON c.id = t.category_id
        INNER JOIN users req ON req.id = t.requester_id
        LEFT JOIN users tech ON tech.id = t.assigned_to_id
        WHERE $w
        ORDER BY t.created_at ASC
    ");
    $stmt->execute($params);

    $fileName = 'chamados_' . $from->format('Y-m-d') . '_a_' . $to->format('Y-m-d') . '.csv';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // acentos certos no Excel

    // Evita que um texto digitado vire fórmula no Excel
    $cell = static function ($value): string {
        $value = (string) ($value ?? '');
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    };

    fputcsv($out, ['Chamado', 'Aberto em', 'Assunto', 'Unidade', 'Categoria', 'Prioridade', 'Situação', 'Solicitante', 'Técnico', 'Finalizado em', 'Tempo de solução (horas)'], ';');

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $status = (int) $row['was_rejected'] === 1 ? 'rejected' : (string) $row['status'];

        fputcsv($out, [
            '#' . $row['id'],
            date('d/m/Y H:i', strtotime((string) $row['created_at'])),
            $cell($row['subject']),
            $cell($row['unit_name']),
            $cell($row['category_name']),
            rpPriorityLabel((string) $row['priority']),
            rpStatusLabel($status),
            $cell($row['requester_name']),
            $cell($row['tech_name'] ?? ''),
            $row['finished_at'] ? date('d/m/Y H:i', strtotime((string) $row['finished_at'])) : '',
            $row['minutes'] !== null ? number_format(((int) $row['minutes']) / 60, 1, ',', '') : ''
        ], ';');
    }

    fclose($out);
    exit;
}

// ---------- Indicadores ----------

$loadError = '';

try {
    // Abertos no período (inclui os que aguardam aprovação)
    [$w, $params] = rpWhere('t.created_at', 'op', $fromSql, $toSql, $unitId);
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS total, SUM($rejectedSql) AS rejected
        FROM tickets t
        WHERE $w
    ");
    $stmt->execute($params);
    $openedRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $openedTotal = (int) $openedRow['total'];
    $rejectedTotal = (int) $openedRow['rejected'];

    // Finalizados no período + tempo médio
    [$w, $params] = rpWhere($finishedAt, 'fi', $fromSql, $toSql, $unitId);
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS total, AVG($durationSql) AS avg_minutes
        FROM tickets t
        WHERE $finishedSql AND $w
    ");
    $stmt->execute($params);
    $finishedRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $finishedTotal = (int) $finishedRow['total'];
    $avgMinutes = $finishedRow['avg_minutes'] !== null ? (float) $finishedRow['avg_minutes'] : null;

    // Em aberto agora (não depende do período)
    [$w, $params] = rpWhere('', 'now', $fromSql, $toSql, $unitId, false);
    $stmt = $pdo->prepare("
        SELECT
            SUM(t.status IN ('open', 'in_progress', 'pending')) AS backlog,
            SUM(t.status = 'open') AS waiting,
            SUM(t.status = 'pending_approval') AS approval
        FROM tickets t
        WHERE $w
    ");
    $stmt->execute($params);
    $nowRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $backlog = (int) $nowRow['backlog'];
    $waitingTech = (int) $nowRow['waiting'];
    $waitingApproval = (int) $nowRow['approval'];

    // ---------- Gráfico por dia / semana ----------
    $byWeek = $periodDays > 45;
    $buckets = [];
    $cursor = $from;

    if ($byWeek) {
        $cursor = $from->modify('monday this week');
    }

    while ($cursor <= $to) {
        $key = $cursor->format('Y-m-d');
        $buckets[$key] = [
            'label' => $byWeek ? $cursor->format('d/m') : $cursor->format('d/m'),
            'opened' => 0,
            'finished' => 0
        ];
        $cursor = $cursor->modify($byWeek ? '+7 days' : '+1 day');
    }

    $bucketKey = static function (string $date) use ($byWeek): string {
        $d = new DateTimeImmutable(substr($date, 0, 10));
        return $byWeek ? $d->modify('monday this week')->format('Y-m-d') : $d->format('Y-m-d');
    };

    [$w, $params] = rpWhere('t.created_at', 'go', $fromSql, $toSql, $unitId);
    $stmt = $pdo->prepare("SELECT DATE(t.created_at) AS d, COUNT(*) AS n FROM tickets t WHERE $w GROUP BY DATE(t.created_at)");
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $k = $bucketKey((string) $row['d']);
        if (isset($buckets[$k])) {
            $buckets[$k]['opened'] += (int) $row['n'];
        }
    }

    [$w, $params] = rpWhere($finishedAt, 'gf', $fromSql, $toSql, $unitId);
    $stmt = $pdo->prepare("SELECT DATE($finishedAt) AS d, COUNT(*) AS n FROM tickets t WHERE $finishedSql AND $w GROUP BY DATE($finishedAt)");
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $k = $bucketKey((string) $row['d']);
        if (isset($buckets[$k])) {
            $buckets[$k]['finished'] += (int) $row['n'];
        }
    }

    $chartMax = 1;
    foreach ($buckets as $b) {
        $chartMax = max($chartMax, $b['opened'], $b['finished']);
    }

    // ---------- Por unidade ----------
    $unitParams = [];
    $unitFilterSql = '';
    if ($unitId) {
        $unitFilterSql = 'WHERE un.id = :ub_unit';
        $unitParams['ub_unit'] = $unitId;
    }

    $stmt = $pdo->prepare("
        SELECT
            un.id,
            un.name,
            un.active,
            (SELECT COUNT(*) FROM tickets t WHERE t.unit_id = un.id AND t.created_at >= :ub_f1 AND t.created_at < :ub_t1) AS opened,
            (SELECT COUNT(*) FROM tickets t WHERE t.unit_id = un.id AND $finishedSql AND $finishedAt >= :ub_f2 AND $finishedAt < :ub_t2) AS finished,
            (SELECT AVG($durationSql) FROM tickets t WHERE t.unit_id = un.id AND $finishedSql AND $finishedAt >= :ub_f3 AND $finishedAt < :ub_t3) AS avg_minutes,
            (SELECT COUNT(*) FROM tickets t WHERE t.unit_id = un.id AND t.status IN ('open', 'in_progress', 'pending')) AS backlog
        FROM units un
        $unitFilterSql
        ORDER BY un.name ASC
    ");
    $stmt->execute($unitParams + [
        'ub_f1' => $fromSql, 'ub_t1' => $toSql,
        'ub_f2' => $fromSql, 'ub_t2' => $toSql,
        'ub_f3' => $fromSql, 'ub_t3' => $toSql
    ]);
    $byUnit = array_values(array_filter(
        $stmt->fetchAll(PDO::FETCH_ASSOC),
        fn ($r) => (int) $r['active'] === 1 || (int) $r['opened'] + (int) $r['finished'] + (int) $r['backlog'] > 0
    ));

    // ---------- Por técnico ----------
    $techUnitSql = $unitId ? 'AND t.unit_id = :tb_unit' : '';
    $techParams = [
        'tb_f1' => $fromSql, 'tb_t1' => $toSql,
        'tb_f2' => $fromSql, 'tb_t2' => $toSql
    ];
    if ($unitId) {
        $techParams['tb_unit'] = $unitId;
    }

    $stmt = $pdo->prepare("
        SELECT
            u.id,
            u.name,
            u.role,
            u.active,
            SUM(t.status IN ('in_progress', 'pending')) AS in_progress,
            SUM($finishedSql AND $finishedAt >= :tb_f1 AND $finishedAt < :tb_t1) AS finished,
            AVG(CASE WHEN $finishedSql AND $finishedAt >= :tb_f2 AND $finishedAt < :tb_t2 THEN $durationSql END) AS avg_minutes
        FROM users u
        INNER JOIN tickets t ON t.assigned_to_id = u.id $techUnitSql
        GROUP BY u.id, u.name, u.role, u.active
        HAVING in_progress > 0 OR finished > 0
        ORDER BY finished DESC, in_progress DESC, u.name ASC
    ");
    $stmt->execute($techParams);
    $byTech = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ---------- Por categoria (abertos no período) ----------
    [$w, $params] = rpWhere('t.created_at', 'cb', $fromSql, $toSql, $unitId);
    $stmt = $pdo->prepare("
        SELECT c.name, COUNT(*) AS n
        FROM tickets t
        INNER JOIN categories c ON c.id = t.category_id
        WHERE $w
        GROUP BY c.id, c.name
        ORDER BY n DESC, c.name ASC
    ");
    $stmt->execute($params);
    $byCategory = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ---------- Por situação (abertos no período, situação de hoje) ----------
    [$w, $params] = rpWhere('t.created_at', 'sb', $fromSql, $toSql, $unitId);
    $stmt = $pdo->prepare("
        SELECT
            CASE WHEN $rejectedSql THEN 'rejected' ELSE t.status END AS st,
            COUNT(*) AS n
        FROM tickets t
        WHERE $w
        GROUP BY st
    ");
    $stmt->execute($params);
    $statusCounts = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $statusCounts[(string) $row['st']] = (int) $row['n'];
    }

    $statusOrder = ['pending_approval', 'open', 'in_progress', 'pending', 'resolved', 'closed', 'rejected'];
    $byStatus = [];
    foreach ($statusOrder as $st) {
        if (!empty($statusCounts[$st])) {
            $byStatus[] = ['status' => $st, 'n' => $statusCounts[$st]];
        }
    }
} catch (Throwable $e) {
    error_log('Erro ao montar relatórios: ' . $e->getMessage());
    $loadError = 'Não foi possível montar o relatório. Consulte o log.';
}

$categoryMax = 1;
foreach ($byCategory ?? [] as $row) {
    $categoryMax = max($categoryMax, (int) $row['n']);
}

$statusMax = 1;
foreach ($byStatus ?? [] as $row) {
    $statusMax = max($statusMax, (int) $row['n']);
}

function rpUrl(array $changes = []): string
{
    $params = array_merge([
        'p' => $_GET['p'] ?? null,
        'from' => $_GET['from'] ?? null,
        'to' => $_GET['to'] ?? null,
        'unit' => $_GET['unit'] ?? null
    ], $changes);

    if (($params['p'] ?? '') !== 'custom') {
        unset($params['from'], $params['to']);
    }

    $params = array_filter($params, fn ($v) => $v !== null && $v !== '' && $v !== '0');
    return '/app/views/reports/index.php' . ($params ? '?' . http_build_query($params) : '');
}

$statusClass = [
    'open' => 'open',
    'in_progress' => 'progress',
    'pending' => 'pending',
    'pending_approval' => 'approval',
    'resolved' => 'resolved',
    'closed' => 'closed',
    'rejected' => 'closed'
];

$periodText = rpDateBr($from->format('Y-m-d')) . ' a ' . rpDateBr($to->format('Y-m-d'));
$unitText = $unitId ? (string) $unitsById[$unitId]['name'] : 'todas as unidades';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Relatórios | Help Desk JR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=2">
    <style>
        .rp-head-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .rp-head-actions .jr2-btn svg { width: 16px; height: 16px; }

        .rp-filters {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            gap: 10px;
            margin-bottom: 18px;
        }

        .rp-presets {
            display: inline-flex;
            padding: 3px;
            border: 1px solid var(--border, #e5e3dc);
            border-radius: 10px;
            background: #fff;
        }

        .rp-presets a {
            padding: 7px 12px;
            border-radius: 7px;
            color: var(--text-2);
            font-size: 13px;
            font-weight: 500;
            text-decoration: none;
            white-space: nowrap;
            transition: background .15s ease, color .15s ease;
        }

        .rp-presets a:hover { background: #f1f0ec; color: var(--text); }
        .rp-presets a.active { background: var(--text); color: #fff; }

        .rp-filters form {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
        }

        .rp-filters .jr2-input,
        .rp-filters .jr2-select { width: auto; min-width: 150px; }

        .rp-filters [hidden] { display: none !important; }

        .rp-dates { display: none; align-items: center; gap: 6px; }
        .rp-dates.is-open { display: inline-flex; }
        .rp-dates span { color: var(--muted); font-size: 13px; }

        .rp-period-note {
            margin: -8px 0 16px;
            color: var(--muted);
            font-size: 13px;
        }

        .rp-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
            margin-top: 16px;
        }

        .rp-chart-wrap { padding: 18px 20px 14px; }

        .rp-legend {
            display: flex;
            gap: 16px;
            color: var(--text-2);
            font-size: 12px;
        }

        .rp-legend i {
            display: inline-block;
            width: 10px;
            height: 10px;
            margin-right: 6px;
            border-radius: 3px;
            vertical-align: -1px;
        }

        .rp-c-open { background: #c9c6bd; }
        .rp-c-done { background: #2f6f5a; }

        .rp-chart {
            display: flex;
            align-items: flex-end;
            gap: 3px;
            height: 180px;
            padding-top: 8px;
            border-bottom: 1px solid var(--border, #e5e3dc);
            overflow-x: auto;
        }

        .rp-col {
            position: relative;
            flex: 1 0 14px;
            height: 100%;
            display: flex;
            align-items: flex-end;
            justify-content: center;
            gap: 2px;
        }

        .rp-col b {
            width: 45%;
            max-width: 14px;
            min-height: 0;
            border-radius: 3px 3px 0 0;
            transform-origin: bottom;
            animation: rpGrow .6s cubic-bezier(.2, .8, .2, 1) both;
        }

        .rp-col b.is-zero { min-height: 0; }
        .rp-col:hover { background: #f6f5f1; border-radius: 4px 4px 0 0; }

        .rp-col-tip {
            position: absolute;
            bottom: calc(100% + 6px);
            left: 50%;
            z-index: 2;
            transform: translateX(-50%);
            padding: 6px 9px;
            border-radius: 7px;
            background: #26251f;
            color: #fff;
            font-size: 11px;
            line-height: 1.45;
            white-space: nowrap;
            pointer-events: none;
            opacity: 0;
            transition: opacity .12s ease;
        }

        .rp-col:hover .rp-col-tip,
        .rp-col:focus .rp-col-tip { opacity: 1; }

        .rp-axis {
            display: flex;
            justify-content: space-between;
            margin-top: 6px;
            color: var(--muted);
            font-size: 11px;
        }

        @keyframes rpGrow { from { transform: scaleY(0); } to { transform: scaleY(1); } }

        .rp-num {
            font-variant-numeric: tabular-nums;
            color: var(--text);
            font-weight: 500;
        }

        .jr2-table.rp-table { min-width: 440px; }
        .rp-table th, .rp-table td { padding-left: 10px; padding-right: 10px; white-space: nowrap; }
        .rp-head-note { color: var(--muted); font-size: 12px; }

        .rp-table td:not(:first-child),
        .rp-table th:not(:first-child) { text-align: right; }

        .rp-empty-small {
            padding: 28px 20px;
            color: var(--muted);
            font-size: 13px;
            text-align: center;
        }

        .rp-bars { padding: 18px 20px; }

        .rp-status-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            margin-right: 7px;
            border-radius: 50%;
            background: currentColor;
        }

        @media (prefers-reduced-motion: reduce) {
            .rp-col b { animation: none; }
        }

        @media (max-width: 980px) {
            .rp-grid { grid-template-columns: 1fr; }
        }

        @media (max-width: 640px) {
            .rp-presets { width: 100%; overflow-x: auto; }
            .rp-filters form, .rp-filters .jr2-select { width: 100%; }
            .rp-dates.is-open { display: flex; width: 100%; }
            .rp-dates .jr2-input { flex: 1; min-width: 0; }
        }
    </style>
</head>
<body class="jr2">
<?php require_once dirname(__DIR__) . '/layouts/sidebar.php'; ?>

<main class="jr2-main">
    <header class="jr2-topbar">
        <span class="jr2-topbar-title">Help Desk JR</span>
        <div class="jr2-topbar-user">
            <?= h($_SESSION['user']['name'] ?? 'Usuário') ?>
            <small><?= $role === 'admin' ? 'Administrador' : 'Técnico' ?></small>
        </div>
    </header>

    <section class="jr2-content">
        <div class="jr2-heading">
            <div>
                <h1>Relatórios</h1>
                <p>Como está o atendimento de <?= h($unitText) ?>, de <?= h($periodText) ?>.</p>
            </div>
            <div class="rp-head-actions">
                <a href="<?= h(rpUrl(['export' => 'csv'])) ?>" class="jr2-btn jr2-btn-ghost" data-no-loading>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>
                    Baixar planilha
                </a>
            </div>
        </div>

        <div class="rp-filters">
            <nav class="rp-presets" aria-label="Período">
                <?php foreach (['7', '30', '90', 'month'] as $key): ?>
                    <a href="<?= h(rpUrl(['p' => $key, 'from' => null, 'to' => null])) ?>" class="<?= $preset === $key ? 'active' : '' ?>"><?= h($presets[$key]) ?></a>
                <?php endforeach; ?>
                <a href="#" id="rpCustomToggle" class="<?= $preset === 'custom' ? 'active' : '' ?>">Escolher datas</a>
            </nav>

            <form method="GET" action="/app/views/reports/index.php" id="rpFilterForm">
                <input type="hidden" name="p" id="rpPresetInput" value="<?= h($preset) ?>">
                <span class="rp-dates <?= $preset === 'custom' ? 'is-open' : '' ?>" id="rpDates">
                    <input type="date" name="from" class="jr2-input" value="<?= h($from->format('Y-m-d')) ?>" max="<?= h($today->format('Y-m-d')) ?>" aria-label="Data inicial" <?= $preset === 'custom' ? 'required' : 'disabled' ?>>
                    <span>até</span>
                    <input type="date" name="to" class="jr2-input" value="<?= h($to->format('Y-m-d')) ?>" max="<?= h($today->format('Y-m-d')) ?>" aria-label="Data final" <?= $preset === 'custom' ? 'required' : 'disabled' ?>>
                </span>
                <select name="unit" class="jr2-select" aria-label="Unidade" id="rpUnit">
                    <option value="0">Todas as unidades</option>
                    <?php foreach ($units as $unit): ?>
                        <option value="<?= (int) $unit['id'] ?>" <?= $unitId === (int) $unit['id'] ? 'selected' : '' ?>>
                            <?= h($unit['name']) ?><?= (int) $unit['active'] === 1 ? '' : ' (inativa)' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="jr2-btn jr2-btn-primary" id="rpApply" <?= $preset === 'custom' ? '' : 'hidden' ?>>Aplicar</button>
            </form>
        </div>

        <?php if ($filterError): ?>
            <div class="jr2-alert jr2-alert-error" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <?= h($filterError) ?> Mostrando os últimos 30 dias.
            </div>
        <?php endif; ?>

        <?php if ($loadError): ?>
            <div class="jr2-alert jr2-alert-error" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <?= h($loadError) ?>
            </div>
        <?php else: ?>

        <!-- Indicadores -->
        <section class="jr2-stats">
            <div class="jr2-stat">
                <div class="jr2-stat-top">
                    Abertos no período
                    <span class="jr2-stat-icon is-info"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></span>
                </div>
                <div class="jr2-stat-value"><?= $openedTotal ?></div>
                <div class="jr2-stat-desc"><?= $rejectedTotal ? $rejectedTotal . ' recusado(s) pelo supervisor' : 'Chamados novos em ' . $periodDays . ' dia(s)' ?></div>
            </div>
            <div class="jr2-stat">
                <div class="jr2-stat-top">
                    Finalizados no período
                    <span class="jr2-stat-icon is-success"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l5 5L20 7"/></svg></span>
                </div>
                <div class="jr2-stat-value"><?= $finishedTotal ?></div>
                <div class="jr2-stat-desc">Resolvidos ou fechados pela TI</div>
            </div>
            <div class="jr2-stat">
                <div class="jr2-stat-top">
                    Em aberto agora
                    <span class="jr2-stat-icon is-warning"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span>
                </div>
                <div class="jr2-stat-value"><?= $backlog ?></div>
                <div class="jr2-stat-desc"><?= $waitingTech ?> sem técnico<?= $waitingApproval ? ' · ' . $waitingApproval . ' aguardando aprovação' : '' ?></div>
            </div>
            <div class="jr2-stat">
                <div class="jr2-stat-top">
                    Tempo médio de solução
                    <span class="jr2-stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 2h4M12 14l3-3"/><circle cx="12" cy="14" r="8"/></svg></span>
                </div>
                <div class="jr2-stat-value" style="font-size: 26px;"><?= h(rpDuration($avgMinutes)) ?></div>
                <div class="jr2-stat-desc">Da abertura até a finalização</div>
            </div>
        </section>

        <!-- Gráfico -->
        <section class="jr2-card">
            <div class="jr2-card-head">
                <h2>Abertos x finalizados <?= $byWeek ? 'por semana' : 'por dia' ?></h2>
                <div class="rp-legend">
                    <span><i class="rp-c-open"></i>Abertos</span>
                    <span><i class="rp-c-done"></i>Finalizados</span>
                </div>
            </div>
            <div class="rp-chart-wrap">
                <div class="rp-chart" role="img" aria-label="Gráfico de chamados abertos e finalizados no período">
                    <?php $i = 0; foreach ($buckets as $key => $b): ?>
                        <?php
                            $ho = round($b['opened'] / $chartMax * 100, 1);
                            $hf = round($b['finished'] / $chartMax * 100, 1);
                            $tipDate = $byWeek ? 'Semana de ' . date('d/m', strtotime($key)) : date('d/m', strtotime($key));
                        ?>
                        <div class="rp-col" tabindex="0">
                            <b class="rp-c-open" style="height: <?= $ho ?>%; animation-delay: <?= min($i * 12, 400) ?>ms"></b>
                            <b class="rp-c-done" style="height: <?= $hf ?>%; animation-delay: <?= min($i * 12 + 40, 440) ?>ms"></b>
                            <span class="rp-col-tip"><strong><?= h($tipDate) ?></strong><br><?= $b['opened'] ?> aberto(s) · <?= $b['finished'] ?> finalizado(s)</span>
                        </div>
                    <?php $i++; endforeach; ?>
                </div>
                <?php $keys = array_keys($buckets); ?>
                <div class="rp-axis">
                    <span><?= h(date('d/m', strtotime((string) reset($keys)))) ?></span>
                    <?php if (count($keys) > 2): ?>
                        <span><?= h(date('d/m', strtotime((string) $keys[intdiv(count($keys), 2)]))) ?></span>
                    <?php endif; ?>
                    <span><?= h(date('d/m', strtotime((string) end($keys)))) ?></span>
                </div>
            </div>
        </section>

        <div class="rp-grid">
            <!-- Por unidade -->
            <section class="jr2-card">
                <div class="jr2-card-head">
                    <h2>Por unidade</h2>
                </div>
                <?php if (!$byUnit): ?>
                    <div class="rp-empty-small">Nenhuma unidade com chamados.</div>
                <?php else: ?>
                    <div class="jr2-table-wrap">
                        <table class="jr2-table rp-table">
                            <thead>
                                <tr>
                                    <th>Unidade</th>
                                    <th>Abertos</th>
                                    <th>Finalizados</th>
                                    <th>Em aberto</th>
                                    <th>Tempo médio</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($byUnit as $row): ?>
                                    <tr>
                                        <td><span class="jr2-person-name"><?= h($row['name']) ?></span></td>
                                        <td><span class="rp-num"><?= (int) $row['opened'] ?></span></td>
                                        <td><span class="rp-num"><?= (int) $row['finished'] ?></span></td>
                                        <td><span class="rp-num"><?= (int) $row['backlog'] ?></span></td>
                                        <td class="jr2-muted"><?= h(rpDuration($row['avg_minutes'] !== null ? (float) $row['avg_minutes'] : null)) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <!-- Por técnico -->
            <section class="jr2-card">
                <div class="jr2-card-head">
                    <h2>Por técnico</h2>
                </div>
                <?php if (!$byTech): ?>
                    <div class="rp-empty-small">Nenhum chamado assumido por técnico neste período.</div>
                <?php else: ?>
                    <div class="jr2-table-wrap">
                        <table class="jr2-table rp-table">
                            <thead>
                                <tr>
                                    <th>Técnico</th>
                                    <th>Atendendo agora</th>
                                    <th>Finalizados</th>
                                    <th>Tempo médio</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($byTech as $row): ?>
                                    <tr>
                                        <td>
                                            <span class="jr2-person-name"><?= h($row['name']) ?></span>
                                            <?php if ((int) $row['active'] !== 1): ?><span class="jr2-muted"> (inativo)</span><?php endif; ?>
                                        </td>
                                        <td><span class="rp-num"><?= (int) $row['in_progress'] ?></span></td>
                                        <td><span class="rp-num"><?= (int) $row['finished'] ?></span></td>
                                        <td class="jr2-muted"><?= h(rpDuration($row['avg_minutes'] !== null ? (float) $row['avg_minutes'] : null)) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <!-- Por categoria -->
            <section class="jr2-card">
                <div class="jr2-card-head">
                    <h2>Por categoria</h2>
                    <span class="rp-head-note">Abertos no período</span>
                </div>
                <?php if (!$byCategory): ?>
                    <div class="rp-empty-small">Nenhum chamado aberto neste período.</div>
                <?php else: ?>
                    <div class="rp-bars">
                        <?php foreach ($byCategory as $row): ?>
                            <div class="jr2-bar-row">
                                <div class="jr2-bar-label">
                                    <span><?= h($row['name']) ?></span>
                                    <strong><?= (int) $row['n'] ?></strong>
                                </div>
                                <div class="jr2-bar-track">
                                    <div class="jr2-bar-fill" style="width: <?= round((int) $row['n'] / $categoryMax * 100, 1) ?>%"></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <!-- Por situação -->
            <section class="jr2-card">
                <div class="jr2-card-head">
                    <h2>Situação hoje</h2>
                    <span class="rp-head-note">Dos abertos no período</span>
                </div>
                <?php if (!$byStatus): ?>
                    <div class="rp-empty-small">Nenhum chamado aberto neste período.</div>
                <?php else: ?>
                    <div class="rp-bars">
                        <?php foreach ($byStatus as $row): ?>
                            <div class="jr2-bar-row">
                                <div class="jr2-bar-label">
                                    <span class="jr2-status jr2-status-<?= h($statusClass[$row['status']]) ?>" style="padding:0;background:none;"><?= h(rpStatusLabel($row['status'])) ?></span>
                                    <strong><?= (int) $row['n'] ?></strong>
                                </div>
                                <div class="jr2-bar-track">
                                    <div class="jr2-bar-fill" style="width: <?= round((int) $row['n'] / $statusMax * 100, 1) ?>%"></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <?php endif; ?>
    </section>
</main>

<script src="/assets/js/sidebar.js" defer></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('rpFilterForm');
    var unit = document.getElementById('rpUnit');
    var dates = document.getElementById('rpDates');
    var apply = document.getElementById('rpApply');
    var presetInput = document.getElementById('rpPresetInput');
    var toggle = document.getElementById('rpCustomToggle');

    // Trocar a unidade já aplica (no modo "Escolher datas" espera o Aplicar)
    if (unit && form) {
        unit.addEventListener('change', function () {
            if (presetInput.value !== 'custom') form.submit();
        });
    }

    // "Escolher datas" mostra os campos de data
    if (toggle) {
        toggle.addEventListener('click', function (event) {
            event.preventDefault();
            presetInput.value = 'custom';
            dates.classList.add('is-open');
            dates.querySelectorAll('input').forEach(function (input) { input.disabled = false; input.required = true; });
            apply.hidden = false;
            document.querySelectorAll('.rp-presets a').forEach(function (a) { a.classList.remove('active'); });
            toggle.classList.add('active');
            var first = dates.querySelector('input');
            if (first) first.focus();
        });
    }
});
</script>
</body>
</html>
