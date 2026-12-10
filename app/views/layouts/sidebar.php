<?php
// Ícones do menu (desenhos em SVG, no estilo traço fino)
function jrMenuIcon(string $name): string
{
    $paths = [
        'dashboard'  => '<path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .709-1.528l7-5.999a2 2 0 0 1 2.582 0l7 5.999A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
        'tickets'    => '<path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 17v2"/><path d="M13 11v2"/>',
        'users'      => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'units'      => '<path d="M6 22V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v18Z"/><path d="M6 12H4a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h2"/><path d="M18 9h2a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-2"/><path d="M10 6h4"/><path d="M10 10h4"/><path d="M10 14h4"/><path d="M10 18h4"/>',
        'categories' => '<path d="M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.42 0l6.58-6.58a2.426 2.426 0 0 0 0-3.42z"/><circle cx="7.5" cy="7.5" r="1" fill="currentColor"/>',
        'reports'    => '<path d="M3 3v16a2 2 0 0 0 2 2h16"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>',
        'logout'     => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
    ];

    return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($paths[$name] ?? '')
        . '</svg>';
}

$currentPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

$userName = $_SESSION['user']['name'] ?? 'Usuário';
$userRole = $_SESSION['user']['role'] ?? '';

$menuItems = [
    [
        'label' => 'Dashboard',
        'icon' => jrMenuIcon('dashboard'),
        'url' => '/index.php',
        'active' => $currentPath === '/index.php' || $currentPath === '/'
    ],
    [
        'label' => 'Chamados',
        'icon' => jrMenuIcon('tickets'),
        'url' => '/app/views/tickets/index.php',
        'active' => str_contains($currentPath, '/tickets/')
    ],
];

// Usuários: somente administrador e técnico
if (in_array($userRole, ['admin', 'technician'], true)) {
    $menuItems[] = [
        'label' => 'Usuários',
        'icon' => jrMenuIcon('users'),
        'url' => '/app/views/users/index.php',
        'active' => str_contains($currentPath, '/users/')
    ];
}

// Unidades: acesso visual exclusivo do administrador
if ($userRole === 'admin') {
    $menuItems[] = [
        'label' => 'Unidades',
        'icon' => jrMenuIcon('units'),
        'url' => '/app/views/units/index.php',
        'active' => str_contains($currentPath, '/units/')
    ];

    $menuItems[] = [
        'label' => 'Categorias',
        'icon' => jrMenuIcon('categories'),
        'url' => '/app/views/categories/index.php',
        'active' => str_contains($currentPath, '/categories/')
    ];
}

// Relatórios: administrador e técnico
if (in_array($userRole, ['admin', 'technician'], true)) {
    $menuItems[] = [
        'label' => 'Relatórios',
        'icon' => jrMenuIcon('reports'),
        'url' => '/app/views/reports/index.php',
        'active' => str_contains($currentPath, '/reports/')
    ];
}
?>

<aside class="jr-sidebar" id="jrSidebar">
    <div class="jr-sidebar-top">
        <a href="/index.php" class="jr-brand">
            <img src="/assets/img/logo-jr-mark.png?v=1" class="jr-brand-logo" alt="JR Promoções" width="38" height="38">
            <span class="jr-brand-name">Help Desk</span>
        </a>

        <button
            type="button"
            class="jr-sidebar-toggle"
            id="jrSidebarToggle"
            title="Recolher menu"
            aria-label="Recolher ou expandir menu"
            aria-expanded="true"
        >
            <span class="jr-menu-lines" aria-hidden="true">
                <span></span>
                <span></span>
                <span></span>
            </span>
        </button>
    </div>

    <div class="jr-sidebar-section">
        <span class="jr-sidebar-label">MENU PRINCIPAL</span>

        <nav class="jr-sidebar-nav">
            <?php foreach ($menuItems as $item): ?>
                <a
                    href="<?= htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') ?>"
                    class="jr-sidebar-link <?= $item['active'] ? 'active' : '' ?>"
                    title="<?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>"
                >
                    <span class="jr-sidebar-icon"><?= $item['icon'] ?></span>
                    <span class="jr-sidebar-text"><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
    </div>

    <div class="jr-sidebar-bottom">
        <a href="/app/views/profile/index.php" class="jr-sidebar-user jr-profile-link <?= str_contains($currentPath, '/profile/') ? 'active' : '' ?>" title="Meu perfil">
            <div class="jr-user-avatar">
                <?= htmlspecialchars(strtoupper(substr($userName, 0, 1)), ENT_QUOTES, 'UTF-8') ?>
            </div>
            <div class="jr-user-info">
                <strong><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></strong>
                <span><?= htmlspecialchars([
                    'admin' => 'Administrador',
                    'supervisor' => 'Supervisor',
                    'technician' => 'Técnico',
                    'collaborator' => 'Colaborador'
                ][$userRole] ?? 'Usuário', ENT_QUOTES, 'UTF-8') ?> · Meu perfil</span>
            </div>
        </a>

        <a href="/app/views/auth/logout.php" class="jr-sidebar-link jr-logout-link" title="Sair do sistema">
            <span class="jr-sidebar-icon"><?= jrMenuIcon('logout') ?></span>
            <span class="jr-sidebar-text">Sair</span>
        </a>
    </div>
</aside>
<style>
    /* Ícones do menu em SVG */
    .jr-sidebar .jr-sidebar-icon svg {
        width: 18px;
        height: 18px;
        display: block;
    }
    /* Logo da JR no topo do menu */
    .jr-sidebar .jr-brand-logo {
        width: 38px;
        height: 38px;
        flex: 0 0 auto;
        object-fit: contain;
        transition: transform .3s cubic-bezier(.2, .8, .2, 1);
    }
    .jr-sidebar .jr-brand:hover .jr-brand-logo {
        transform: rotate(-8deg) scale(1.05);
    }
    @media (prefers-reduced-motion: reduce) {
        .jr-sidebar .jr-brand:hover .jr-brand-logo { transform: none; }
    }

    /* Bloco do usuário no rodapé do menu: leva para "Meu perfil" */
    .jr-sidebar .jr-profile-link {
        color: inherit;
        text-decoration: none;
        border-radius: 10px;
        transition: background .15s ease;
    }
    .jr-sidebar .jr-profile-link:hover,
    .jr-sidebar .jr-profile-link.active {
        background: #e8e8e8;
    }
</style>
<script>
/* Aplica o estado do menu (aberto/recolhido) antes de desenhar a página,
   para ele não "pular" a cada troca de tela. Depois libera as animações. */
(function () {
    var sidebar = document.getElementById('jrSidebar');
    if (!sidebar) return;
    try {
        if (localStorage.getItem('jr_helpdesk_sidebar_collapsed') === 'true') {
            sidebar.classList.add('collapsed');
        }
    } catch (e) {}
    window.addEventListener('load', function () {
        requestAnimationFrame(function () {
            requestAnimationFrame(function () { sidebar.classList.add('jr-ready'); });
        });
    });
})();
</script>
<script src="/assets/js/motion.js?v=1" defer></script>
