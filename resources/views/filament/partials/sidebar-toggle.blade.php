<div x-data x-init="
    const sidebar = $el.closest('#fi-main-sidebar');
    const hoverDevice = window.matchMedia('(min-width: 1024px) and (hover: hover)');
    sidebar.addEventListener('mouseenter', () => { if (hoverDevice.matches) $store.sidebar.open(); });
    sidebar.addEventListener('mouseleave', () => { if (hoverDevice.matches && ! sidebar.contains(document.activeElement)) $store.sidebar.close(); });
    sidebar.addEventListener('focusin', () => { if (hoverDevice.matches) $store.sidebar.open(); });
    sidebar.addEventListener('focusout', (event) => { if (hoverDevice.matches && ! sidebar.contains(event.relatedTarget) && ! sidebar.matches(':hover')) $store.sidebar.close(); });
" hidden></div>
