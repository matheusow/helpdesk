document.addEventListener('DOMContentLoaded', function () {

    const sidebar = document.getElementById('jrSidebar');
    const toggleButton = document.getElementById('jrSidebarToggle');

    // Verifica se o menu existe na página
    if (!sidebar || !toggleButton) {
        return;
    }

    const STORAGE_KEY = 'jr_helpdesk_sidebar_collapsed';

    // Recupera a preferência salva
    let isCollapsed = false;

    try {
        isCollapsed = localStorage.getItem(STORAGE_KEY) === 'true';
    } catch (error) {
        isCollapsed = false;
    }

    // Aplica o estado inicial
    function updateSidebar(collapsed) {

        sidebar.classList.toggle('collapsed', collapsed);

        toggleButton.setAttribute(
            'title',
            collapsed ? 'Expandir menu' : 'Recolher menu'
        );

        toggleButton.setAttribute(
            'aria-label',
            collapsed ? 'Expandir menu' : 'Recolher menu'
        );

        toggleButton.setAttribute(
            'aria-expanded',
            collapsed ? 'false' : 'true'
        );

        try {
            localStorage.setItem(STORAGE_KEY, collapsed);
        } catch (error) {
            // O menu continua funcionando sem armazenamento local.
        }

    }

    // Inicializa o menu
    updateSidebar(isCollapsed);

    // Evento do botão
    toggleButton.addEventListener('click', function () {

        isCollapsed = !sidebar.classList.contains('collapsed');

        updateSidebar(isCollapsed);

    });

    // Tooltips dos itens do menu
    const menuLinks = sidebar.querySelectorAll('.jr-sidebar-link');

    menuLinks.forEach(function (link) {

        const label = link.querySelector('.jr-sidebar-text');

        if (label) {
            link.setAttribute('title', label.textContent.trim());
        }

    });

});
