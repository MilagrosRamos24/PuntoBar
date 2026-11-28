(() => {
    'use strict';

    const selectores = new WeakMap();
    const normalizar = texto => texto.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim();

    function iniciar(select) {
        if (selectores.has(select)) return selectores.get(select);

        const desplegable = document.createElement('div');
        desplegable.className = 'pb-selector-productos';
        desplegable.innerHTML = `
            <button type="button" class="pb-selector-boton" data-abrir-selector aria-expanded="false"></button>
            <div class="pb-selector-panel" hidden>
                <input type="search" aria-label="Buscar producto por nombre" placeholder="Buscar por nombre…" autocomplete="off">
                <div class="pb-selector-resultados" role="group" aria-label="Productos"></div>
                <p class="pb-selector-vacio" role="status" hidden>No hay productos que coincidan.</p>
            </div>`;

        const boton = desplegable.querySelector('button');
        const panel = desplegable.querySelector('.pb-selector-panel');
        const campo = panel.querySelector('input');
        const resultados = panel.querySelector('.pb-selector-resultados');
        const vacio = panel.querySelector('.pb-selector-vacio');
        boton.id = select.id + '-selector';
        panel.id = select.id + '-panel';
        boton.setAttribute('aria-controls', panel.id);

        function actualizar() {
            boton.textContent = select.selectedOptions[0]?.textContent.trim() || 'Elegí un producto';
            const consulta = normalizar(campo.value);
            const botones = [...select.options].filter(opcion =>
                opcion.value && normalizar(opcion.dataset.nombreProducto || opcion.label).includes(consulta)
            ).map(opcion => {
                const item = document.createElement('button');
                item.type = 'button';
                item.textContent = opcion.label.trim();
                item.disabled = opcion.disabled;
                item.value = opcion.value;
                item.setAttribute('aria-pressed', String(opcion.selected));
                return item;
            });
            resultados.replaceChildren(...botones);
            vacio.hidden = botones.length > 0;
        }

        function abrir() {
            if (select.disabled) return;
            panel.hidden = false;
            boton.setAttribute('aria-expanded', 'true');
            actualizar();
            campo.focus();
        }

        function cerrar(devolverFoco = false) {
            panel.hidden = true;
            boton.setAttribute('aria-expanded', 'false');
            campo.value = '';
            if (devolverFoco) boton.focus();
        }

        boton.addEventListener('click', () => panel.hidden ? abrir() : cerrar());
        campo.addEventListener('input', actualizar);
        resultados.addEventListener('click', evento => {
            const opcion = evento.target.closest('button');
            if (!opcion || opcion.disabled || select.disabled) return;
            select.value = opcion.value;
            select.dispatchEvent(new Event('change', { bubbles: true }));
            actualizar();
            cerrar(true);
        });
        desplegable.addEventListener('focusout', evento => {
            if (!desplegable.contains(evento.relatedTarget)) cerrar();
        });
        desplegable.addEventListener('keydown', evento => {
            if (panel.hidden) return;
            if (evento.key === 'Escape') {
                evento.preventDefault();
                evento.stopPropagation();
                cerrar(true);
            }
            if (evento.target === campo && ['Enter', 'ArrowDown'].includes(evento.key)) {
                evento.preventDefault();
                const primero = resultados.querySelector('button:not(:disabled)');
                if (evento.key === 'Enter') primero?.click();
                else primero?.focus();
            }
        });
        select.addEventListener('invalid', evento => {
            evento.preventDefault();
            abrir();
        });

        const label = select.labels[0];
        if (label) label.htmlFor = boton.id;
        select.insertAdjacentElement('afterend', desplegable);
        select.hidden = true;
        selectores.set(select, actualizar);
        return actualizar;
    }

    document.querySelectorAll('[data-selector-productos] select[name="producto_id"]').forEach(select => iniciar(select)());
    document.addEventListener('pb:productos-actualizados', evento => iniciar(evento.target)());
})();
