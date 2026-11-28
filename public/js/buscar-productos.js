(() => {
    'use strict';

    function normalizar(texto) {
        return texto.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim();
    }

    document.addEventListener('keydown', evento => {
        if (evento.key === 'Enter' && evento.target.matches('[data-buscar-producto]')) {
            evento.preventDefault();
        }
    });

    // Escuchar desde el documento también cubre los formularios renderizados de nuevo.
    document.addEventListener('input', evento => {
        const campo = evento.target;
        if (!(campo instanceof HTMLInputElement) || !campo.matches('[data-buscar-producto]')) return;

        const contenedor = campo.closest('[data-buscador-productos]');
        if (!contenedor) return;

        const consulta = normalizar(campo.value);
        let hayCoincidencias = false;

        contenedor.querySelectorAll('[data-nombre-producto]').forEach(producto => {
            const coincide = normalizar(producto.dataset.nombreProducto).includes(consulta);
            producto.hidden = !coincide;
            hayCoincidencias ||= coincide;
        });

        const selector = contenedor.querySelector('select[name="producto_id"]');
        if (selector) {
            selector.querySelectorAll('optgroup').forEach(grupo => {
                grupo.hidden = !grupo.querySelector('option:not([hidden])');
            });
            if (selector.selectedOptions[0]?.hidden) selector.value = '';
        }

        contenedor.querySelector('[data-sin-coincidencias]').hidden = !consulta || hayCoincidencias;
    });
})();
