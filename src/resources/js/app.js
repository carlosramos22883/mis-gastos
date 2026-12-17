import Alpine from 'alpinejs';
import collapse from '@alpinejs/collapse';
import Croppie from 'croppie';
import 'croppie/croppie.css';
import Swal from 'sweetalert2';
import TomSelect from 'tom-select';
import 'tom-select/dist/css/tom-select.css';

// Hacer Tom Select disponible globalmente
window.TomSelect = TomSelect;

window.formatMoneyInput = function (input) {
    const raw = String(input.value || '').replace(/,/g, '').replace(/[^\d.]/g, '');
    if (!raw) {
        input.value = '';
        return;
    }
    const [integerPart, decimalPart = ''] = raw.split('.');
    const integer = (integerPart || '0').replace(/\D/g, '') || '0';
    input.value = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + `.${decimalPart.replace(/\D/g, '').padEnd(2, '0').slice(0, 2)}`;
};


// =============================================================================
// RESALTAR UN REGISTRO AL LLEGAR (?resaltar=ID): desde la ficha de un contacto u otro enlace
// Tablas AJAX: filas con data-record-id · listas fijas y estados de cuenta: data-movimiento
// =============================================================================
window.resaltarElemento = function (el) {
    if (!el) return false;
    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    const clases = ['resaltado-registro', 'bg-primary-50', 'dark:bg-primary-900/40', 'outline', 'outline-2', 'outline-primary-500', '-outline-offset-2'];
    el.classList.add(...clases);
    setTimeout(() => el.classList.remove(...clases), 6000);
    return true;
};
window.resaltarDesdeUrl = function (raiz = document) {
    const id = new URLSearchParams(window.location.search).get('resaltar');
    if (!id || !/^\d+$/.test(id)) return false;
    return window.resaltarElemento(raiz.querySelector(`[data-movimiento="${id}"]`));
};
document.addEventListener('DOMContentLoaded', () => window.resaltarDesdeUrl());

// ==========================================
// AYUDANTES DE FORMULARIO (fechas, dinero, límites de campos)
// Globales: los usan ajaxForm y los formularios de TODAS las pantallas, tengan o no tabla de datos.
// ==========================================
window.validateDateInput = function (input) {
    const digits = input.value.replace(/\D/g, '').slice(0, 8);
    const wrapper = input.closest('.relative');
    const picker = wrapper?.querySelector('[data-date-picker]');
    const error = wrapper?.querySelector('[data-date-error]');
    const fail = (message) => {
        input.value = '';
        if (picker) picker.value = '';
        if (error) {
            error.textContent = message;
            error.classList.remove('hidden');
        }
        return false;
    };

    if (!digits) {
        if (!input.required) {
            if (error) error.classList.add('hidden');
            return true;
        }
        return fail('La fecha es obligatoria.');
    }
    if (digits.length !== 8) return fail('Usa el formato dd/mm/aaaa.');

    const day = Number(digits.slice(0, 2));
    const month = Number(digits.slice(2, 4));
    const year = Number(digits.slice(4));
    const date = new Date(year, month - 1, day);
    if (date.getFullYear() !== year || date.getMonth() !== month - 1 || date.getDate() !== day) {
        return fail('La fecha no es válida.');
    }

    const iso = `${year.toString().padStart(4, '0')}-${digits.slice(2, 4)}-${digits.slice(0, 2)}`;
    if (picker?.min && iso < picker.min || picker?.max && iso > picker.max) {
        return fail('La fecha debe estar dentro del ciclo permitido.');
    }

    input.value = `${digits.slice(0, 2)}/${digits.slice(2, 4)}/${digits.slice(4)}`;
    if (picker) picker.value = iso;
    if (error) {
        error.textContent = '';
        error.classList.add('hidden');
    }
    return true;
};

window.syncDateInput = function (picker) {
    const display = picker.closest('.relative')?.querySelector('[data-date-input]');
    if (display && picker.value) {
        const [year, month, day] = picker.value.split('-');
        display.value = `${day}/${month}/${year}`;
        display.dispatchEvent(new Event('input', { bubbles: true }));
        display.dispatchEvent(new Event('change', { bubbles: true }));
        display.closest('.relative')?.querySelector('[data-date-error]')?.classList.add('hidden');
    }
};

window.applyClientFieldLimits = function (root = document) {
    if (!document.body) return;
    const limits = {
        name: 255, nombre: 255, descripcion: 500, email: 255,
        codigo: 10, simbolo: 10, search: 255, color: 7,
    };
    root.querySelectorAll('input[name], textarea[name]').forEach((input) => {
        const limit = limits[input.name];
        if (limit && !input.maxLength) input.maxLength = limit;
        if (limit && input.value.length > limit) input.value = input.value.slice(0, limit);
    });
    if (!window.clientFieldLimitObserver) {
        window.clientFieldLimitObserver = new MutationObserver(() => window.applyClientFieldLimits());
        window.clientFieldLimitObserver.observe(document.body, { childList: true, subtree: true });
    }
};
window.applyClientFieldLimits();

document.addEventListener('input', (event) => {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || !input.matches('[data-money-input]')) return;

    const [integerPart, decimalPart] = input.value.replace(/[^\d.]/g, '').split('.');
    const integer = (integerPart || '0').replace(/^0+(?=\d)/, '');
    input.value = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',')
        + (decimalPart === undefined ? '' : `.${decimalPart.slice(0, 2)}`);
});

document.addEventListener('blur', (event) => {
    if (event.target instanceof HTMLInputElement && event.target.matches('[data-money-input]')) {
        window.formatMoneyInput(event.target);
    }
}, true);

document.addEventListener('submit', (event) => {
    event.target.querySelectorAll('[data-money-input]').forEach((input) => {
        input.value = input.value.replace(/,/g, '');
        if (input.value && !input.value.includes('.')) input.value += '.00';
        if (input.value) {
            const [integer, decimals = ''] = input.value.split('.');
            input.value = `${integer}.${decimals.padEnd(2, '0').slice(0, 2)}`;
        }
    });
});

document.addEventListener('input', (event) => {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || !input.matches('[data-date-input]')) return;
    const digits = input.value.replace(/\D/g, '').slice(0, 8);
    input.value = digits.length > 4 ? `${digits.slice(0, 2)}/${digits.slice(2, 4)}/${digits.slice(4)}` :
        digits.length > 2 ? `${digits.slice(0, 2)}/${digits.slice(2)}` : digits;
});

// ==========================================
// MANEJADOR DE TABLA DE DATOS AJAX (WEB)
// ==========================================
document.addEventListener('alpine:init', () => {
    Alpine.data('dataTableHandler', () => ({
        tableBodyHtml: '',
        paginationHtml: '',
        loading: false,
        hasFilters: false,
        activeFilterCount: 0,
        isProcessing: false,

        init() {
            const tbody = document.getElementById('ajax-table-body');
            const pagination = document.getElementById('ajax-pagination');
            const container = document.getElementById('data-table-container');

            if (tbody) this.tableBodyHtml = tbody.innerHTML;
            if (pagination) this.paginationHtml = pagination.innerHTML;

            // Viene de un enlace a un registro concreto (ej. un movimiento desde la ficha de un contacto)
            const resaltar = new URLSearchParams(window.location.search).get('resaltar');
            if (resaltar && /^\d+$/.test(resaltar)) {
                this.highlightRecordId = resaltar;
                // Se marca ya y otra vez cuando la tabla termina de recargarse (la recarga reemplaza las filas)
                this.$nextTick(() => window.resaltarElemento(document.querySelector(`[data-record-id="${resaltar}"]`)));
            }

            this.defaultSort = container?.dataset.defaultSort || 'created_at';
            this.defaultDirection = container?.dataset.defaultDirection || 'desc';

            this.updateFilterState();
            this.attachFormListeners();
            this.attachPerPageListener();

            const urlParams = new URLSearchParams(window.location.search);
            if (!urlParams.has('sort')) {
                const form = document.getElementById('data-table-form');
                if (form) {
                    const sortInput = form.querySelector('input[name="sort"]');
                    const directionInput = form.querySelector('input[name="direction"]');
                    if (sortInput) sortInput.value = this.defaultSort;
                    if (directionInput) directionInput.value = this.defaultDirection;
                }
            }

            window.addEventListener('refresh-table', (event) => {
                const form = document.getElementById('data-table-form');
                if (!form) return;

                const refreshFormData = new FormData(form);
                const targetPage = event.detail?.redirect_to_page;
                if (targetPage) {
                    refreshFormData.set('page', targetPage);
                    const pageInput = form.querySelector('input[name="page"]');
                    if (pageInput) pageInput.value = targetPage;
                }
                this.highlightRecordId = event.detail?.highlight_id || null;
                this.fetchData(form.action, refreshFormData);
            });

            // ✅ AGREGA ESTO: Forzar la carga de datos frescos al inicializar el componente
            setTimeout(() => {
                const form = document.getElementById('data-table-form');
                if (form) {
                    this.fetchData(form.action, new FormData(form));
                }
            }, 100);
        },
        

        attachFormListeners() {
            const form = document.getElementById('data-table-form');
            if (!form) return;

            // Intercepta el envío del formulario
            form.addEventListener('submit', (e) => {
                if (this.isProcessing) return;
                e.preventDefault();
                this.fetchData(form.action, new FormData(form));
            });

            // Escucha cambios para actualizar el botón "Limpiar"
            form.addEventListener('input', () => this.updateFilterState());
            form.addEventListener('change', () => this.updateFilterState());
        },

        attachPerPageListener() {
            // Escucha el evento personalizado del selector "Por página"
            window.addEventListener('per-page-changed', (e) => {
                if (this.isProcessing) return; // <-- EVITA BUCLE

                const form = document.getElementById('data-table-form');
                if (!form) return;

                const formData = new FormData(form);
                formData.set('per_page', e.detail.value);

                this.fetchData(form.action, formData);
            });
        },

        updateFilterState() {
            const form = document.getElementById('data-table-form');
            if (!form) return;

            const formData = new FormData(form);
            const activeKeys = new Set();

            for (let [key, value] of formData.entries()) {
                if (['page', 'per_page', 'sort', 'direction', '_token'].includes(key)) continue;
                if (form.querySelector(`[data-keep][name="${key}"]`)) continue; // contexto (ej. ciclo), no es un filtro
                if (value && value.trim() !== '') {
                    // Los campos de fecha envían "x" y "x_display": cuentan como un solo filtro
                    activeKeys.add(key.replace(/_display$/, ''));
                }
            }
            this.hasFilters = activeKeys.size > 0;
            activeKeys.delete('search');
            this.activeFilterCount = activeKeys.size;
        },

        clearFilters() {
            const form = document.getElementById('data-table-form');
            if (!form) return;

            const searchInput = form.querySelector('input[name="search"]');
            if (searchInput) {
                searchInput.value = '';
                searchInput.dispatchEvent(new Event('input'));
            }

            form.querySelectorAll('select').forEach(select => {
                if (['per_page', 'sort', 'direction'].includes(select.name)) return;

                if (select.tomselect) {
                    select.tomselect.clear();
                } else {
                    select.value = '';
                    select.dispatchEvent(new Event('change'));
                }
            });

            this.updateFilterState();
            this.fetchData(form.action, new FormData(form));
        },

        handleSort(field) {
            const form = document.getElementById('data-table-form');
            if (!form) return;

            const sortInput = form.querySelector('input[name="sort"]');
            const directionInput = form.querySelector('input[name="direction"]');
            const pageInput = form.querySelector('input[name="page"]');

            if (!sortInput || !directionInput) return;

            // Determinar la nueva dirección basándonos en el estado REAL actual
            let newDirection = 'asc';

            if (sortInput.value === field) {
                newDirection = directionInput.value === 'asc'
                    ? 'desc'
                    : 'asc';
            }

            // Actualizar los inputs ocultos
            sortInput.value = field;
            directionInput.value = newDirection;

            if (pageInput) {
                pageInput.value = '1';
            }

            // Crear FormData DESPUÉS de actualizar los inputs
            const formData = new FormData(form);

            // Asegurar los valores
            formData.set('sort', field);
            formData.set('direction', newDirection);
            formData.set('page', '1');

            // Enviar petición AJAX
            this.fetchData(form.action, formData);
        },

        async fetchData(baseUrl, formData) {
            if (this.isProcessing) return;

            this.isProcessing = true;
            this.loading = true;

            try {
                const url = new URL(baseUrl, window.location.origin);

                // Agregar parámetros del formulario a la URL de forma limpia
                for (let [key, value] of formData.entries()) {
                    if (value) {
                        url.searchParams.set(key, value);
                    }
                }

                const response = await fetch(url.toString(), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                });

                if (response.ok) {
                    const data = await response.json();
                    this.tableBodyHtml = data.html;
                    this.paginationHtml = data.pagination;
                    // Tarjetas de resumen (efectivo, cuentas…): data-cash-card="clave" se llena con data[clave]
                    document.querySelectorAll('[data-cash-card]').forEach((card) => {
                        const value = card.querySelector('[data-cash-value]');
                        const nuevo = data[card.dataset.cashCard];
                        if (!value || nuevo === undefined) return;
                        const monto = Number(nuevo).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                        value.textContent = `${value.dataset.cashSymbol || ''} ${monto}`;
                    });

                    window.history.pushState({}, '', url.toString());

                    setTimeout(() => {
                        if (typeof Alpine !== 'undefined' && typeof Alpine.initTree === 'function') {
                            const tbody = document.getElementById('ajax-table-body');
                            const pagination = document.getElementById('ajax-pagination');

                            if (tbody) Alpine.initTree(tbody);
                            if (pagination) Alpine.initTree(pagination);
                            if (this.highlightRecordId) {
                                window.resaltarElemento(document.querySelector(`[data-record-id="${this.highlightRecordId}"]`));
                                this.highlightRecordId = null;
                            }
                        }
                    }, 50);
                } else {
                    console.error("Error en la respuesta:", response.status);
                }
            } catch (error) {
                console.error('Error AJAX:', error);
                showAlert('error', 'Error', 'No se pudieron cargar los datos.');
            } finally {
                this.loading = false;
                this.isProcessing = false;
            }
        },
    }));
});


window.deleteItem = function (id, name, url) {
    showConfirm('¿Eliminar?', `¿Estás seguro de eliminar a "${name}"?`, () => performDelete(url));
};

// Cancela un compromiso. Si pertenece a una serie activa, pregunta si cancelar solo este pago o también los siguientes.
window.cancelCommitment = function (name, url, isSeries) {
    if (!isSeries) {
        showConfirm('¿Cancelar compromiso?', `Se cancelará "${name}".`, () => performDelete(url));
        return;
    }
    Swal.fire({
        icon: 'warning',
        title: '¿Cancelar compromiso?',
        text: `"${name}" se repite. ¿Qué deseas cancelar?`,
        showDenyButton: true,
        showCancelButton: true,
        confirmButtonText: 'Solo este pago',
        denyButtonText: 'Este y los siguientes',
        cancelButtonText: 'Volver',
        timer: 0,
        customClass: {
            confirmButton: 'swal-btn-danger',
            denyButton: 'swal-btn-danger',
            cancelButton: 'swal-btn-secondary',
            actions: 'swal-actions',
        },
    }).then((result) => {
        if (result.isConfirmed) {
            performDelete(url);
        } else if (result.isDenied) {
            const seriesUrl = new URL(url, window.location.origin);
            seriesUrl.searchParams.set('alcance', 'serie');
            performDelete(seriesUrl.toString());
        }
    });
};

// Un DELETE con confirmación ya hecha (ej. quitar el pago de un participante de un evento)
window.performDeleteUrl = (url) => performDelete(url);

async function performDelete(url) {
    try {
        const formData = new FormData();
        formData.append('_method', 'DELETE');
        formData.append('_token', document.querySelector('meta[name="csrf-token"]').content);

        // Obtener la página actual de la URL
        const urlParams = new URLSearchParams(window.location.search);
        const currentPage = urlParams.get('page') || '1';
        const perPage = urlParams.get('per_page') || '10';

        // Agregar página y per_page a la URL
        const deleteUrl = new URL(url, window.location.origin);
        deleteUrl.searchParams.set('page', currentPage);
        deleteUrl.searchParams.set('per_page', perPage);

        const response = await fetch(deleteUrl.toString(), {
            method: 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        });

        if (response.ok) {
            const data = await response.json();
            await showAlert('success', '¡Éxito!', data.message || 'Registro eliminado correctamente.');
            window.dispatchEvent(new CustomEvent('refresh-table', {
                detail: { ...data, redirect_to_page: data.redirect_to_page || currentPage }
            }));
        } else {
            const data = await response.json();
            showAlert('error', 'Error', data.message || 'No se pudo eliminar.');
        }
    } catch (error) {
        showAlert('error', 'Error de conexión', 'No se pudo comunicar con el servidor.');
    }
}

// Acción puntual (aceptar, salir, quitar…) con confirmación opcional; al terminar recarga la página.
window.confirmAction = function (title, text, url, method = 'POST') {
    const run = async () => {
        const formData = new FormData();
        formData.append('_method', method);
        formData.append('_token', document.querySelector('meta[name="csrf-token"]').content);
        try {
            const response = await fetch(url, {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                const first = data.errors ? Object.values(data.errors)[0]?.[0] : null;
                showAlert('error', 'Error', first || data.message || 'No se pudo completar la acción.');
                return;
            }
            await showAlert('success', '¡Listo!', data.message);
            window.location.reload();
        } catch (error) {
            showAlert('error', 'Error de conexión', 'No se pudo comunicar con el servidor.');
        }
    };
    title ? showConfirm(title, text, run) : run();
};

// Función para exportar datos con los filtros actuales
window.exportData = function (format) {
    const form = document.getElementById('data-table-form');
    if (!form) return;

    // Construir URL base de exportación
    // La ruta de exportación viene del componente (exportRoute); "actual + /export" queda como respaldo
    const exportUrl = new URL(form.dataset.exportUrl || `${window.location.pathname}/export`, window.location.origin);

    // Obtener todos los valores del formulario
    const formData = new FormData(form);

    // Agregar cada parámetro a la URL
    for (let [key, value] of formData.entries()) {
        if (value && value.trim() !== '') {
            exportUrl.searchParams.append(key, value);
        }
    }

    // Agregar el formato de exportación
    exportUrl.searchParams.append('format', format);

    // Reemplazar la ruta base con la ruta de exportación
    // (asumiendo que la exportación está en la misma ruta base)

    // Abrir la exportación en una nueva pestaña
    window.open(exportUrl.toString(), '_blank');
};


// ==========================================
// MANEJADOR DE FORMULARIOS AJAX REUTILIZABLE
// ==========================================
document.addEventListener('alpine:init', () => {
    Alpine.data('rolePermissions', () => ({
        init() {
            this.syncPermissionControls();
        },
        permissionChanged(event) {
            const checkbox = event.target;
            if (checkbox.dataset.permissionAction === 'view' && !checkbox.checked) {
                document.querySelectorAll(`[data-permission-module="${checkbox.dataset.permissionModule}"]`)
                    .forEach((input) => {
                        input.checked = false;
                    });
            }
            this.syncPermissionControls();
        },
        syncPermissionControls() {
            document.querySelectorAll('[data-permission-module]').forEach((input) => {
                if (input.dataset.permissionAction === 'view') return;
                const view = document.querySelector(
                    `[data-permission-module="${input.dataset.permissionModule}"][data-permission-action="view"]`
                );
                input.disabled = !view?.checked;
                if (input.disabled) input.checked = false;
            });
        },
    }));

    // Tabla que se ordena en el navegador (sin recargar): encabezados <x-th-ordenable campo="..."> y filas con data-orden-{campo}
    // (los campos de texto se comparan como texto; "fecha" y "monto" como vienen: Y-m-d y número)
    Alpine.data('tablaOrdenable', (campo = 'fecha', direccion = 'desc') => ({
        campo,
        direccion,

        ordenar(nuevo) {
            this.direccion = this.campo === nuevo ? (this.direccion === 'asc' ? 'desc' : 'asc') : 'asc';
            this.campo = nuevo;
            const tbody = this.$el.querySelector('tbody');
            const filas = [...tbody.querySelectorAll(':scope > tr[data-orden-fecha]')];
            const valor = (fila) => fila.dataset[`orden${nuevo[0].toUpperCase()}${nuevo.slice(1)}`] ?? '';
            const signo = this.direccion === 'asc' ? 1 : -1;
            filas.sort((a, b) => {
                const comparar = nuevo === 'monto'
                    ? parseFloat(valor(a)) - parseFloat(valor(b))
                    : valor(a).localeCompare(valor(b), 'es', { sensitivity: 'base' });
                // Empate: el más reciente primero
                return signo * comparar || b.dataset.ordenFecha.localeCompare(a.dataset.ordenFecha);
            });
            filas.forEach((fila) => tbody.appendChild(fila));
        },
    }));

    /**
     * Aviso de un gasto que pasa su presupuesto (o de un presupuesto ya pasado): de qué otras categorías cubrir lo que
     * se pasa. Al elegir, sugiere repartirlo en partes iguales (sin pasar lo que le queda a cada una); los montos se
     * pueden cambiar mientras sumen justo lo que se pasa. window.cubrirPresupuesto(detalle, 'gasto' | 'manual')
     * devuelve {modo: 'cubrir', traspasos} | {modo: 'pasarme'} | null (cancelar).
     */
    Alpine.data('cubrirPresupuesto', () => ({
        abierto: false,
        modo: 'gasto',
        detalle: null,
        filas: [],
        resolver: null,

        init() {
            window.cubrirPresupuesto = (detalle, modo = 'gasto') => new Promise((resolve) => {
                this.detalle = detalle;
                this.modo = modo;
                this.filas = (detalle.opciones || []).map((o) => ({ ...o, elegida: false, monto: '' }));
                this.resolver = resolve;
                this.abierto = true;
            });
        },

        centavos(v) { return Math.round(Number(String(v ?? '').replace(/,/g, '')) * 100) || 0; },
        dinero(c) { return `$ ${(c / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`; },
        get repartir() { return this.modo === 'repartir'; },
        // Repartir: se sugiere pasar todo lo que le queda, pero se puede pasar menos (la suma no puede pasar lo que le queda)
        get excedente() { return this.repartir ? this.centavos(this.detalle?.disponible) : this.centavos(this.detalle?.excedente); },
        get elegidas() { return this.filas.filter((f) => f.elegida); },
        get suma() { return this.elegidas.reduce((t, f) => t + this.centavos(f.monto), 0); },
        get falta() { return this.excedente - this.suma; },
        excede(f) { return !this.repartir && f.elegida && this.centavos(f.monto) > this.centavos(f.disponible); },
        get valido() {
            if (this.repartir) return this.elegidas.length > 0 && this.falta >= 0 && this.elegidas.every((f) => this.centavos(f.monto) > 0);
            return this.elegidas.length > 0 && this.falta === 0 && !this.elegidas.some((f) => this.excede(f) || this.centavos(f.monto) <= 0);
        },
        get aviso() {
            if (!this.elegidas.length) return '';
            if (this.repartir) {
                if (this.falta < 0) return `Solo le quedan ${this.dinero(this.excedente)}: bájale ${this.dinero(-this.falta)} a los montos.`;
                return this.elegidas.some((f) => this.centavos(f.monto) <= 0) ? 'Quita las categorías sin monto.' : '';
            }
            if (this.elegidas.some((f) => this.excede(f))) return 'Una categoría no tiene tanto disponible.';
            if (this.falta > 0) {
                const sinUsar = this.elegidas.reduce((t, f) => t + Math.max(0, this.centavos(f.disponible) - this.centavos(f.monto)), 0);
                return sinUsar >= this.falta ? `Te faltan ${this.dinero(this.falta)}: súbele a los montos.` : `Te faltan ${this.dinero(this.falta)}: elige otra categoría para que alcance.`;
            }
            if (this.falta < 0) return `Te sobran ${this.dinero(-this.falta)}: bájale a los montos.`;
            return '';
        },

        // Partes iguales entre las elegidas; si a una no le alcanza su parte, lo que falta pasa a las otras
        sugerir() {
            let resto = this.excedente;
            const elegidas = this.repartir ? [...this.elegidas] : [...this.elegidas].sort((a, b) => this.centavos(a.disponible) - this.centavos(b.disponible));
            elegidas.forEach((f, i) => {
                const quedan = elegidas.length - i;
                const parte = quedan === 1 ? resto : Math.floor(resto / quedan);
                const toma = this.repartir ? parte : Math.min(parte, this.centavos(f.disponible));
                f.monto = (toma / 100).toFixed(2);
                resto -= toma;
            });
            this.filas.filter((f) => !f.elegida).forEach((f) => { f.monto = ''; });
        },

        cerrar(valor) {
            this.abierto = false;
            const resolver = this.resolver;
            this.resolver = null;
            resolver?.(valor);
        },
        cubrir() {
            if (!this.valido) return;
            this.cerrar({ modo: 'cubrir', traspasos: this.elegidas.map((f) => ({ presupuesto_id: f.presupuesto_id, monto: (this.centavos(f.monto) / 100).toFixed(2) })) });
        },
    }));

    // Cubrir a mano un presupuesto que ya se pasó, o repartir lo que le queda a otras (detalle del presupuesto)
    window.cubrirPresupuestoAMano = async (detalle, url, modo = 'manual') => {
        const decision = await window.cubrirPresupuesto(detalle, modo);
        if (!decision) return;
        const datos = new FormData();
        decision.traspasos.forEach((t, i) => {
            datos.set(`traspasos[${i}][presupuesto_id]`, t.presupuesto_id);
            datos.set(`traspasos[${i}][monto]`, t.monto);
        });
        const respuesta = await fetch(url, { method: 'POST', body: datos, headers: {
            'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content } });
        const data = await respuesta.json().catch(() => ({}));
        if (respuesta.ok) {
            await showAlert('success', '¡Listo!', data.message);
            window.location.reload();
        } else {
            showAlert('error', modo === 'repartir' ? 'No se pudo pasar' : 'No se pudo cubrir', Object.values(data.errors || {})[0]?.[0] || data.message || 'Ocurrió un error.');
        }
    };

    Alpine.data('ajaxForm', (onSuccessCallback) => ({
        loading: false,
        errors: {},
        // Un formulario que registra varios gastos (uno por categoría, ej. «Pagar aquí»): lo decidido en el aviso de
        // presupuesto de cada categoría, por su clave (el servidor la manda en presupuesto.clave)
        decisiones: {},

        async submit(e, confirmado = false, presupuesto = null) {
            this.loading = true;
            this.errors = {};
            const form = e.target;
            form.querySelectorAll('[data-money-input]').forEach((input) => {
                input.value = input.value.replace(/,/g, '');
            });
            let datesValid = true;
            form.querySelectorAll('[data-date-input]').forEach((input) => {
                datesValid = validateDateInput(input) && datesValid;
            });
            if (!datesValid) {
                this.loading = false;
                return;
            }
            applyClientFieldLimits(form);
            const formData = new FormData(form);
            if (confirmado) formData.set('confirmar', '1');
            // Gasto que revisa su presupuesto: "revisar" o lo que se eligió en el aviso (cubrir con otras o pasarme)
            if (presupuesto) {
                formData.set('presupuesto', presupuesto.modo);
                (presupuesto.traspasos || []).forEach((t, i) => {
                    formData.set(`traspasos[${i}][presupuesto_id]`, t.presupuesto_id);
                    formData.set(`traspasos[${i}][monto]`, t.monto);
                });
            } else if (form.hasAttribute('data-revisar-presupuesto')) {
                formData.set('presupuesto', 'revisar');
            }
            Object.entries(this.decisiones).forEach(([clave, d]) => {
                formData.set(`presupuestos[${clave}][modo]`, d.modo);
                (d.traspasos || []).forEach((t, i) => {
                    formData.set(`presupuestos[${clave}][traspasos][${i}][presupuesto_id]`, t.presupuesto_id);
                    formData.set(`presupuestos[${clave}][traspasos][${i}][monto]`, t.monto);
                });
            });
            const tableForm = document.getElementById('data-table-form');
            if (tableForm) {
                const tableFields = [
                    'search', 'amount', 'from', 'to', 'tipo', 'categoria',
                    'activo', 'sort', 'direction', 'per_page', 'cycle',
                ];
                const tableData = new FormData(tableForm);

                tableFields.forEach((name) => {
                    const value = tableData.get(name);
                    formData.set(`table_${name}`, value ?? '');
                    if (['sort', 'direction', 'per_page', 'cycle'].includes(name) && value !== null && value !== '') {
                        formData.set(name, value);
                    }
                });
            }

            try {
                const response = await fetch(form.action, {
                    method: form.method,
                    body: formData,
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json' // Le dice a Laravel que espere/devuelva JSON
                    }
                });

                if (response.status === 422) {
                    const data = await response.json();

                    // Error "confirmar": el servidor pide aceptar una advertencia (ej. sobregirar una tarjeta); si se acepta, se reenvía
                    // El gasto pasa su presupuesto: se elige de qué categorías cubrirlo (o pasarse) y se reenvía
                    if (data.presupuesto && data.errors?.presupuesto && Object.keys(data.errors).length === 1) {
                        this.clearValidationErrors();
                        const decision = await window.cubrirPresupuesto(data.presupuesto, 'gasto');
                        if (decision) {
                            this.loading = false;
                            if (data.presupuesto.clave !== undefined) {
                                this.decisiones = { ...this.decisiones, [data.presupuesto.clave]: decision };
                                return await this.submit(e, confirmado, presupuesto);
                            }
                            return await this.submit(e, confirmado, decision);
                        }
                        this.decisiones = {};
                        return;
                    }
                    if (!confirmado && data.errors?.confirmar && Object.keys(data.errors).length === 1) {
                        this.clearValidationErrors();
                        const { isConfirmed } = await Swal.fire({
                            icon: 'warning', title: '¿Registrar de todas formas?', text: data.errors.confirmar[0],
                            showCancelButton: true, confirmButtonText: 'Sí, registrar', cancelButtonText: 'Cancelar', timer: 0, showConfirmButton: true,
                            customClass: { confirmButton: 'swal-btn-danger', cancelButton: 'swal-btn-secondary', actions: 'swal-actions' },
                        });
                        if (isConfirmed) {
                            this.loading = false;
                            return await this.submit(e, true, presupuesto);
                        }
                        return;
                    }
                    this.errors = data.errors;
                    this.showValidationErrors();
                } else if (response.ok) {
                    // Éxito
                    this.clearValidationErrors();
                    const data = await response.json();
                    if (onSuccessCallback) {
                        await onSuccessCallback(data);
                    } else {
                        window.dispatchEvent(new CustomEvent('refresh-table', { detail: data }));
                    }
                } else {
                    showAlert('error', 'Error', 'Ocurrió un error inesperado en el servidor.');
                }
            } catch (error) {
                console.error('Error AJAX:', error);
                showAlert('error', 'Error de conexión', 'No se pudo comunicar con el servidor.');
            } finally {
                this.loading = false;
            }
        },

        showValidationErrors() {
            this.clearValidationErrors();
            const root = this.$el.tagName === 'FORM' ? this.$el : (this.$el.querySelector('form') || document);
            const sinCampo = [];

            for (const [field, messages] of Object.entries(this.errors)) {
                let input;

                // CASO ESPECIAL: Permisos (grupo de checkboxes)
                if (field === 'permissions') {
                    input = document.getElementById('permissions-error-container');
                } else {
                    // Comportamiento normal para inputs de texto, selects, etc.
                    // Solo dentro de este formulario (en la página puede haber otros con campos del mismo nombre);
                    // "cargos.0.monto" se busca como "cargos[0][monto]"
                    const corchetes = field.split('.').map((p, i) => (i === 0 ? p : `[${p}]`)).join('');
                    input = root.querySelector(`[name="${CSS.escape(field)}"], [name="${CSS.escape(corchetes)}"], [name="${CSS.escape(field)}[]"]`);
                    if (!input) {
                        sinCampo.push(messages[0]);
                    }
                }

                if (input) {
                    if (field === 'permissions') {
                        // Para el contenedor de permisos, solo mostramos el mensaje
                        input.classList.remove('hidden');
                        input.innerHTML = `
                            <svg class="w-4 h-4 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/>
                            </svg>
                            ${messages[0]}
                        `;
                    } else {
                        // Comportamiento normal para otros campos
                        input.classList.add('border-red-500', 'focus:ring-red-500', 'focus:border-red-500');
                        input.classList.remove('border-gray-300', 'dark:border-gray-600', 'focus:ring-primary-500', 'focus:border-primary-500');

                        const errorDiv = document.createElement('p');
                        errorDiv.className = 'mt-1 text-xs flex items-center gap-1 text-red-600 dark:text-red-400 font-medium';
                        errorDiv.innerHTML = `
                            <svg class="w-4 h-4 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/>
                            </svg>
                            ${messages[0]}
                        `;
                        const errorContainer = input.closest('.relative.w-full') || input.parentElement;
                        errorContainer.appendChild(errorDiv);
                    }
                }
            }
            if (sinCampo.length) {
                showAlert('error', 'Revisa los datos', sinCampo.join(' '));
            }
        },

        clearValidationErrors() {
            // Limpiar bordes rojos
            document.querySelectorAll('.border-red-500').forEach(el => {
                el.classList.remove('border-red-500', 'focus:ring-red-500', 'focus:border-red-500');
                el.classList.add('border-gray-300', 'dark:border-gray-600', 'focus:ring-primary-500', 'focus:border-primary-500');
            });

            // Limpiar el contenedor especial de permisos
            const permError = document.getElementById('permissions-error-container');
            if (permError) {
                permError.classList.add('hidden');
                permError.innerHTML = '';
            }

            // Limpiar mensajes de error (usa un selector más simple)
            document.querySelectorAll('.text-red-600').forEach(el => {
                // Solo elimina si es un mensaje de error de validación (no otros elementos rojos)
                if (el.parentElement && el.tagName === 'P' && el.classList.contains('flex')) {
                    el.remove();
                }
            });

            // Limpieza adicional
            document.querySelectorAll('p.mt-1.text-xs').forEach(el => {
                if (el.classList.contains('text-red-600') || el.querySelector('.text-red-600')) {
                    el.remove();
                }
            });
        }
    }));
});

// ==========================================
// COMPONENTE REUTILIZABLE: RECORTE DE IMÁGENES (Croppie)
// Sirve para cualquier formulario con logo/foto + modal de recorte,
// incluso cuando el formulario entero se inyecta por AJAX dentro de
// otro modal (banco-modal, marca-red-modal, etc). Al ser un x-data
// de Alpine (no un <script> suelto), Alpine lo detecta e inicializa
// automáticamente apenas el HTML se inyecta en el DOM.
//
// Uso en Blade:
// <div x-data="imageCropper({
//         previewId: 'logo-preview',
//         inputId: 'logo-upload',
//         cropContainerId: 'banco-crop-container',
//         cropModalName: 'crop-banco-logo',
//         shape: 'square',        // 'square' | 'circle'
//         outputFormat: 'jpeg',   // 'jpeg' | 'png'
//     })">
//     ...input file con x-on:change="handleSelect($event)"...
//     ...modal con div#cropContainerId y botones
//        x-on:click="cancelCrop()" / x-on:click="saveCrop()"...
// </div>
// ==========================================
document.addEventListener('alpine:init', () => {
    Alpine.data('imageCropper', ({
        previewId,
        inputId,
        cropContainerId,
        cropModalName,
        shape = 'circle',
        viewportSize = 200,
        outputSize = 256,
        outputFormat = 'jpeg',
    }) => ({
        croppieInstance: null,

        handleSelect(event) {
            const file = event.target.files[0];
            if (!file) return;

            const reader = new FileReader();
            reader.onload = (e) => {
                const imageUrl = e.target.result;

                // Abrimos el modal PRIMERO. Si Croppie se inicializa mientras
                // el modal todavía está oculto (display:none), mide 0x0 y el
                // recorte se ve roto/diminuto. $nextTick espera a que Alpine
                // ya haya aplicado el cambio de "show" al DOM antes de crear
                // la instancia de Croppie.
                this.$dispatch('open-modal', cropModalName);

                this.$nextTick(() => {
                    if (this.croppieInstance) {
                        this.croppieInstance.destroy();
                        this.croppieInstance = null;
                    }

                    const container = document.getElementById(cropContainerId);
                    if (!container) return;

                    this.croppieInstance = new Croppie(container, {
                        viewport: { width: viewportSize, height: viewportSize, type: shape },
                        boundary: { width: viewportSize + 100, height: viewportSize + 100 },
                        enableExif: true,
                        enableOrientation: true,
                        enableZoom: true,
                        mouseWheelZoom: true,
                    });

                    this.croppieInstance.bind({ url: imageUrl, orientation: 1 });
                });
            };
            reader.readAsDataURL(file);
        },

        saveCrop() {
            if (!this.croppieInstance) return;

            this.croppieInstance.result({
                type: 'blob',
                size: { width: outputSize, height: outputSize },
                format: outputFormat,
                quality: 0.9,
            }).then((blob) => {
                const extension = outputFormat === 'png' ? 'png' : 'jpg';
                const file = new File([blob], `logo.${extension}`, { type: `image/${outputFormat}` });

                const dataTransfer = new DataTransfer();
                dataTransfer.items.add(file);
                const input = document.getElementById(inputId);
                if (input) input.files = dataTransfer.files;

                // URL.createObjectURL es SÍNCRONO (a diferencia de FileReader),
                // así que la preview queda lista antes de cerrar el modal —
                // sin eso, el cierre podía ganarle la carrera a la lectura
                // async del FileReader y el <img> ya no existía cuando
                // intentábamos setear el .src.
                const preview = document.getElementById(previewId);
                if (preview) preview.src = URL.createObjectURL(blob);

                this.$dispatch('close-modal', cropModalName);
            });
        },

        cancelCrop() {
            // Sin recorte no se envía la imagen original (puede ser enorme o de un formato no admitido)
            const input = document.getElementById(inputId);
            if (input) input.value = '';
            this.$dispatch('close-modal', cropModalName);
        },
    }));
});

// ==========================================
// MANEJO DE ALERTAS DESDE SESIONES FLASH
// ==========================================
document.addEventListener('DOMContentLoaded', function () {
    // Verificar si hay mensajes en localStorage (backup)
    const alertMessage = localStorage.getItem('alertMessage');
    const alertTitle = localStorage.getItem('alertTitle');
    const alertIcon = localStorage.getItem('alertIcon');

    if (alertMessage) {
        showAlert(alertIcon || 'info', alertTitle || 'Información', alertMessage);
        // Limpiar después de mostrar
        localStorage.removeItem('alertMessage');
        localStorage.removeItem('alertTitle');
        localStorage.removeItem('alertIcon');
    }
});

// ==========================================
// Eventos: formulario (participantes, consumos, propina) con el reparto en vivo. El cálculo es el mismo de
// EventoService::calcular (en centavos: la suma de las partes es exactamente el total).
// ==========================================
const red6 = (v) => Math.round(v * 1e6) / 1e6;
// A igualdad de fracción, el centavo que sobra va a quien tenga menos en "exceso" (lo que ya recibió de más)
window.repartirCentavos = function (total, pesos, exceso = {}) {
    const claves = Object.keys(pesos);
    if (!claves.length) return {};
    let suma = claves.reduce((s, k) => s + pesos[k], 0);
    if (suma <= 0) { claves.forEach((k) => { pesos[k] = 1; }); suma = claves.length; }
    const partes = {}; const fracciones = {};
    claves.forEach((k) => { const exacto = total * pesos[k] / suma; partes[k] = Math.floor(exacto + 1e-9); fracciones[k] = red6(exacto - partes[k]); });
    const orden = [...claves].sort((a, b) => (fracciones[b] - fracciones[a]) || (red6(exceso[a] || 0) - red6(exceso[b] || 0)) || (claves.indexOf(a) - claves.indexOf(b)));
    let sobran = total - claves.reduce((s, k) => s + partes[k], 0);
    for (let i = 0; sobran > 0; i++, sobran--) partes[orden[i % orden.length]]++;
    return partes;
};

/** Comparte la imagen de un evento (WhatsApp, etc.); si el navegador no puede compartir archivos, la descarga. */
window.compartirImagen = async function (url, archivo, titulo) {
    try {
        const respuesta = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        if (!respuesta.ok) throw new Error('imagen');
        const blob = await respuesta.blob();
        const file = new File([blob], archivo, { type: 'image/png' });
        if (navigator.canShare?.({ files: [file] })) {
            await navigator.share({ files: [file], title: titulo });
            return;
        }
        const enlace = document.createElement('a');
        enlace.href = URL.createObjectURL(blob);
        enlace.download = archivo;
        enlace.click();
        URL.revokeObjectURL(enlace.href);
    } catch (error) {
        if (error?.name !== 'AbortError') showAlert('error', 'No se pudo compartir', 'Intenta de nuevo o descarga la imagen.');
    }
};

/**
 * Copia la imagen de un evento al portapapeles como una sola imagen PNG (para pegarla en WhatsApp). "Copiar" desde
 * el menú de compartir del sistema guarda la imagen y además el archivo, y WhatsApp pega las dos.
 */
window.copiarImagen = async function (url) {
    try {
        // La promesa va directo al ClipboardItem: Safari exige que el portapapeles se pida en el mismo clic
        const png = fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then((r) => {
            if (!r.ok) throw new Error('imagen');
            return r.blob();
        }).then((blob) => new Blob([blob], { type: 'image/png' }));
        await navigator.clipboard.write([new ClipboardItem({ 'image/png': png })]);
        Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'Imagen copiada', text: 'Ya puedes pegarla en WhatsApp.', timer: 2500, showConfirmButton: false });
    } catch (error) {
        showAlert('error', 'No se pudo copiar', 'Tu navegador no permite copiar imágenes: usa «Compartir imagen».');
    }
};

document.addEventListener('alpine:init', () => {
    // Como la hoja de cálculo: personas en las filas, productos (con precio) en las columnas y en cada celda cuántos pidió
    Alpine.data('eventoForm', (inicial) => ({
        participantes: inicial.participantes,
        productos: inicial.productos,
        pagador: inicial.pagador,
        propinaTipo: inicial.propina_tipo,
        propinaValor: inicial.propina_valor,
        cargosValor: inicial.cargos_valor,
        promocionTipo: inicial.promocion_tipo,
        promocionValor: inicial.promocion_valor,
        opciones: inicial.opciones,
        siguiente: 1000,

        agregarParticipante() {
            this.participantes.push({ uid: this.siguiente++, quien: '', nuevo: '', es_festejado: false, promocion: '' });
        },
        quitarParticipante(uid) {
            this.participantes = this.participantes.filter((p) => p.uid !== uid);
            this.productos.forEach((c) => { delete c.cant[uid]; });
            if (this.pagador === uid) this.pagador = this.participantes[0]?.uid ?? null;
        },
        agregarProducto() {
            this.productos.push({ uid: this.siguiente++, descripcion: '', precio: '', compartido: false, cant: {} });
            this.$nextTick(() => document.querySelector('[data-producto-nuevo]:last-of-type')?.focus());
        },
        quitarProducto(uid) { this.productos = this.productos.filter((c) => c.uid !== uid); },
        /** Producto compartido: todos comieron de él (una porción cada uno). */
        compartirConTodos(c) { this.participantes.forEach((p) => { c.cant[p.uid] = '1'; }); },
        /** Valor que se envía: el del selector o "nuevo:Nombre". */
        quien(p) { return p.quien === '__nuevo' ? (p.nuevo.trim() ? `nuevo:${p.nuevo.trim()}` : '') : p.quien; },
        get pagaElHogar() {
            const p = this.participantes.find((x) => x.uid === this.pagador);
            return !!p && String(p.quien).startsWith('miembro:');
        },
        get hayFestejados() { return this.participantes.some((p) => p.es_festejado); },
        get hayPropina() { return this.propinaTipo !== 'ninguna'; },
        get hayPromocion() { return this.promocionTipo !== 'ninguna'; },
        get hayCargos() { return this.centavos(this.cargosValor) > 0; },
        centavos(texto) { return Math.round((Number(String(texto ?? '').replace(/,/g, '')) || 0) * 100); },
        cantidad(c, uid) { return Math.max(0, parseInt(c.cant[uid], 10) || 0); },
        totalProducto(c) {
            const cantidad = this.participantes.reduce((s, p) => s + this.cantidad(c, p.uid), 0);
            return c.compartido ? (cantidad > 0 ? this.centavos(c.precio) / 100 : 0) : cantidad * this.centavos(c.precio) / 100;
        },
        /** { uid: centavos } de un producto: cantidad × precio, o si es compartido su precio dividido según las porciones. */
        montosProducto(c) {
            const precio = this.centavos(c.precio);
            const pesos = Object.fromEntries(this.participantes.map((p) => [p.uid, this.cantidad(c, p.uid)]).filter(([, n]) => n > 0));
            if (c.compartido) return window.repartirCentavos(precio, pesos);
            return Object.fromEntries(Object.entries(pesos).map(([u, n]) => [u, n * precio]));
        },

        /** { subtotal, propina, cargos, promocion, total, por: { uid: { consumo, propina, cargos, promocion, festejo, total } } } en dólares (igual que EventoService::calcular). */
        get calculo() {
            const uids = this.participantes.map((p) => p.uid);
            const consumo = Object.fromEntries(uids.map((u) => [u, 0]));
            this.productos.forEach((c) => { Object.entries(this.montosProducto(c)).forEach(([u, m]) => { consumo[u] += m; }); });
            const subtotal = Object.values(consumo).reduce((s, v) => s + v, 0);
            const n = Math.max(1, uids.length);
            let propina = 0; let exactas = Object.fromEntries(uids.map((u) => [u, 0]));
            if (this.propinaTipo === 'porcentaje') {
                propina = Math.round(subtotal * (Number(String(this.propinaValor).replace(/,/g, '')) || 0) / 100);
                exactas = Object.fromEntries(uids.map((u) => [u, subtotal > 0 ? propina * consumo[u] / subtotal : 0]));
            } else if (this.propinaTipo === 'monto') {
                propina = this.centavos(this.propinaValor);
                exactas = Object.fromEntries(uids.map((u) => [u, propina / n]));
            }
            const propinas = window.repartirCentavos(propina, { ...exactas });
            // Cargos (envío, servicio): en partes iguales
            const cargo = this.centavos(this.cargosValor);
            const cargos = { ...Object.fromEntries(uids.map((u) => [u, 0])), ...(uids.length ? window.repartirCentavos(cargo, Object.fromEntries(uids.map((u) => [u, 1]))) : {}) };
            // Promoción: repartida entre todos según su consumo, o la de cada persona
            let promos = Object.fromEntries(uids.map((u) => [u, 0]));
            if (this.promocionTipo === 'todos' && uids.length) promos = { ...promos, ...window.repartirCentavos(this.centavos(this.promocionValor), { ...consumo }) };
            else if (this.promocionTipo === 'personas') promos = Object.fromEntries(this.participantes.map((p) => [p.uid, this.centavos(p.promocion)]));
            const promocion = uids.reduce((s, u) => s + (promos[u] || 0), 0);
            const festejados = this.participantes.filter((p) => p.es_festejado).map((p) => p.uid);
            const pagan = uids.filter((u) => !festejados.includes(u));
            const festejo = festejados.reduce((s, u) => s + consumo[u] + (propinas[u] || 0) + cargos[u] - (promos[u] || 0), 0);
            const exceso = Object.fromEntries(uids.map((u) => [u, (propinas[u] || 0) - exactas[u]]));
            const aportes = pagan.length ? window.repartirCentavos(festejo, Object.fromEntries(pagan.map((u) => [u, 1])), exceso) : {};
            const por = {};
            uids.forEach((u) => {
                const f = festejados.includes(u);
                por[u] = { consumo: consumo[u] / 100, propina: (propinas[u] || 0) / 100, cargos: cargos[u] / 100, promocion: (promos[u] || 0) / 100, festejo: (aportes[u] || 0) / 100,
                    total: f ? 0 : (consumo[u] + (propinas[u] || 0) + cargos[u] - (promos[u] || 0) + (aportes[u] || 0)) / 100 };
            });
            return { subtotal: subtotal / 100, propina: propina / 100, cargos: cargo / 100, promocion: promocion / 100, total: (subtotal + propina + cargo - promocion) / 100, festejo: festejo / 100, por };
        },
        dinero(v) { return `${inicial.simbolo} ${Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`; },
    }));
});

// ==========================================
// DESPENSA: lo que hay en casa de un producto (sumar, restar, «se está acabando», «se acabó», vencimiento)
// x-data="despensaProducto({ url, estado })" — estado = DespensaService::estado()
// ==========================================
document.addEventListener('alpine:init', () => {
    Alpine.data('despensaProducto', ({ url, estado }) => ({
        estado,
        enviando: false,

        async cambiar(accion, valor = null) {
            if (this.enviando) return;
            this.enviando = true;
            const datos = new FormData();
            datos.set('_method', 'PATCH');
            datos.set('accion', accion);
            if (valor !== null) datos.set('valor', valor);
            try {
                const respuesta = await fetch(url, { method: 'POST', body: datos, headers: {
                    'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content } });
                const data = await respuesta.json().catch(() => ({}));
                if (!respuesta.ok) {
                    showAlert('error', 'No se pudo guardar', Object.values(data.errors || {})[0]?.[0] || data.message || 'Ocurrió un error.');
                    return;
                }
                this.estado = data.estado;
                window.dispatchEvent(new CustomEvent('despensa-cambio'));
            } catch {
                showAlert('error', 'Sin conexión', 'No se pudo guardar el cambio. Revisa tu conexión.');
            } finally {
                this.enviando = false;
            }
        },

        async escribirCantidad() {
            const { value, isConfirmed } = await Swal.fire({
                title: '¿Cuántos hay en casa?', input: 'number', inputValue: this.estado.en_casa ?? '',
                inputAttributes: { min: 0, max: 999, inputmode: 'numeric' }, showCancelButton: true,
                confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar', timer: 0,
                inputValidator: (v) => (v === '' || Number(v) < 0 || Number(v) > 999 || !Number.isInteger(Number(v))) ? 'Escribe un número de 0 a 999.' : null,
                customClass: { confirmButton: 'swal-btn-primary', cancelButton: 'swal-btn-secondary', actions: 'swal-actions' },
            });
            if (isConfirmed) await this.cambiar('cantidad', value);
        },

        async escribirVence() {
            const { value, isConfirmed } = await Swal.fire({
                title: '¿Cuándo vence?', input: 'date', inputValue: this.estado.vence_el ?? '', showCancelButton: true,
                showDenyButton: !!this.estado.vence_el, denyButtonText: 'Quitar fecha',
                confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar', timer: 0,
                customClass: { confirmButton: 'swal-btn-primary', denyButton: 'swal-btn-secondary', cancelButton: 'swal-btn-secondary', actions: 'swal-actions' },
            }).then((r) => (r.isDenied ? { value: '', isConfirmed: true } : r));
            if (isConfirmed) await this.cambiar('vence', value || null);
        },
    }));

    // x-data="ordenOpciones({ url, ids })": sube o baja una opción del artículo (la favorita primero) y recarga.
    Alpine.data('ordenOpciones', ({ url, ids }) => ({
        ids,
        enviando: false,

        async mover(i, paso) {
            const j = i + paso;
            if (this.enviando || j < 0 || j >= this.ids.length) return;
            const nuevos = [...this.ids];
            [nuevos[i], nuevos[j]] = [nuevos[j], nuevos[i]];
            this.enviando = true;
            const datos = new FormData();
            datos.set('_method', 'PUT');
            nuevos.forEach((id) => datos.append('productos[]', id));
            try {
                const respuesta = await fetch(url, { method: 'POST', body: datos, headers: {
                    'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content } });
                const data = await respuesta.json().catch(() => ({}));
                if (!respuesta.ok) {
                    showAlert('error', 'No se pudo guardar', Object.values(data.errors || {})[0]?.[0] || data.message || 'Ocurrió un error.');
                    return;
                }
                window.location.reload();
            } catch {
                showAlert('error', 'Sin conexión', 'No se pudo guardar el orden. Revisa tu conexión.');
            } finally {
                this.enviando = false;
            }
        },
    }));
});

// ==========================================
// LISTA DE COMPRAS
// enviarDatos(url, método, campos): petición con CSRF que devuelve { ok, data }.
// accionLista(url, { confirmar, titulo }): acción de la lista (agregar lo que falta, terminar) con aviso y recarga.
// x-data="itemCompra({ url, item })": cantidad y «en el carrito» de una cosa de la lista, sin recargar.
// ==========================================
window.enviarDatos = async function (url, metodo, campos = {}) {
    const datos = new FormData();
    if (metodo !== 'POST') datos.set('_method', metodo);
    Object.entries(campos).forEach(([k, v]) => datos.set(k, v));
    try {
        const respuesta = await fetch(url, { method: 'POST', body: datos, headers: {
            'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content } });
        const data = await respuesta.json().catch(() => ({}));
        if (!respuesta.ok) showAlert('error', 'No se pudo guardar', Object.values(data.errors || {})[0]?.[0] || data.message || 'Ocurrió un error.');
        return { ok: respuesta.ok, data };
    } catch {
        showAlert('error', 'Sin conexión', 'No se pudo guardar el cambio. Revisa tu conexión.');
        return { ok: false, data: {} };
    }
};

window.accionLista = async function (url, { confirmar = null, titulo = '¿Continuar?', metodo = 'POST' } = {}) {
    if (confirmar) {
        const r = await Swal.fire({ icon: 'question', title: titulo, text: confirmar, showCancelButton: true, confirmButtonText: 'Sí, continuar',
            cancelButtonText: 'Cancelar', timer: 0, customClass: { confirmButton: 'swal-btn-primary', cancelButton: 'swal-btn-secondary', actions: 'swal-actions' } });
        if (!r.isConfirmed) return;
    }
    const { ok, data } = await window.enviarDatos(url, metodo);
    if (!ok) return;
    await showAlert('success', '¡Listo!', data.message);
    if (data.redirect) window.location = data.redirect; else window.location.reload();
};

document.addEventListener('alpine:init', () => {
    /**
     * Ligar un producto con el suyo en una tienda en línea (ventana Precios): buscar (por código de barras o nombre),
     * elegir «Es este» (con «paquete de» si allá se vende así) o quitar la liga. Al terminar recarga la ventana.
     */
    Alpine.data('enlaceEnLinea', ({ buscarUrl, guardarUrl, recargar, texto }) => ({
        abierto: false,
        buscando: false,
        texto,
        resultados: null,
        unidades: 1,
        error: '',

        async buscar(conTexto = false) {
            this.abierto = true;
            this.buscando = true;
            this.error = '';
            try {
                const url = new URL(buscarUrl, window.location.origin);
                if (conTexto && this.texto.trim()) url.searchParams.set('q', this.texto.trim());
                const respuesta = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } });
                const data = await respuesta.json().catch(() => ({}));
                if (!respuesta.ok) {
                    this.error = Object.values(data.errors || {})[0]?.[0] || data.message || 'No se pudo buscar.';
                    this.resultados = null;
                } else {
                    this.resultados = data.resultados;
                }
            } catch {
                this.error = 'Sin conexión. Intenta de nuevo.';
            } finally {
                this.buscando = false;
            }
        },
        dinero(v) { return v === null ? 'sin precio' : '$ ' + Number(v).toFixed(2); },
        async elegir(r) {
            const { ok, data } = await window.enviarDatos(guardarUrl, 'POST', {
                codigo: r.codigo, nombre: r.nombre, url: r.url || '', imagen: r.imagen || '', precio: r.precio ?? '', unidades: this.unidades || 1,
            });
            if (!ok) return;
            await showAlert('success', '¡Listo!', data.message);
            this.$dispatch('load-producto-modal-form', recargar);
        },
    }));

    /**
     * «Consultar precios» de la lista: pide al servidor un producto a la vez (el servidor exige la pausa entre cada
     * uno y dice cuánto esperar) y muestra el avance. Al terminar, resume y recarga.
     */
    Alpine.data('consultaPrecios', ({ url }) => ({
        corriendo: false,
        avance: '',

        async iniciar() {
            if (this.corriendo) return;
            this.corriendo = true;
            this.avance = 'Empezando…';
            const { ok, data } = await window.enviarDatos(url, 'POST');
            if (!ok) { this.corriendo = false; this.avance = ''; return; }
            if (data.al_dia) {
                this.corriendo = false;
                this.avance = '';
                await showAlert('info', 'Precios al día', data.message);
                return;
            }
            let estado = data.estado;
            const espera = (ms) => new Promise((r) => setTimeout(r, ms));
            while (!estado.terminada) {
                this.avance = `Consultando ${Math.min(estado.hechos + 1, estado.total)} de ${estado.total}…`;
                const paso = await window.enviarDatos(data.siguiente, 'POST');
                if (!paso.ok) { this.corriendo = false; return; }
                estado = paso.data;
                await espera(paso.data.espera ?? 2100);
            }
            this.avance = '';
            const partes = [];
            if (estado.nuevos) partes.push(estado.nuevos === 1 ? 'Se leyó 1 precio.' : `Se leyeron ${estado.nuevos} precios.`);
            if (estado.reusados) partes.push(estado.reusados === 1 ? '1 ya era de hoy.' : `${estado.reusados} ya eran de hoy.`);
            if (estado.fallas) partes.push(estado.fallas === 1 ? '1 no se pudo leer (se muestra el último conocido).' : `${estado.fallas} no se pudieron leer (se muestra el último conocido).`);
            await showAlert('success', 'Precios consultados', partes.join(' ') || 'Listo.');
            window.location.reload();
        },
    }));

    Alpine.data('itemCompra', ({ url, item }) => ({
        item,
        enviando: false,

        async guardar(campos) {
            if (this.enviando) return;
            this.enviando = true;
            const { ok, data } = await window.enviarDatos(url, 'PATCH', campos);
            this.enviando = false;
            if (!ok) return;
            this.item = data.item;
            window.dispatchEvent(new CustomEvent('compra-resumen', { detail: data.resumen }));
        },
        alCarrito() { return this.guardar({ comprado: this.item.comprado ? 0 : 1 }); },
        noHabia() { return this.guardar({ no_habia: this.item.no_habia ? 0 : 1 }); },
        guardarPrecio(valor) {
            const limpio = String(valor ?? '').replace('$', '').replace(',', '.').trim();
            if (limpio === (this.item.precio ?? '')) return null;
            return this.guardar({ precio: limpio });
        },
        subtotal() {
            return this.item.precio === null ? null : (Number(this.item.precio) * this.item.cantidad).toFixed(2);
        },
        mas() { return this.guardar({ cantidad: Math.min(999, this.item.cantidad + 1) }); },
        menos() { return this.item.cantidad > 1 ? this.guardar({ cantidad: this.item.cantidad - 1 }) : null; },
        async quitar(quitarUrl, nombre) {
            showConfirm('¿Quitar de la lista?', `Se quitará "${nombre}".`, async () => {
                const { ok } = await window.enviarDatos(quitarUrl, 'DELETE');
                if (ok) window.location.reload();
            });
        },
    }));
});

window.Alpine = Alpine;
Alpine.plugin(collapse);
Alpine.start();

window.Croppie = Croppie;

// Configuración global de SweetAlert2
const defaultTimer = 3000; // 3 segundos

Swal.mixin({
    timer: defaultTimer,
    timerProgressBar: true,
    showConfirmButton: true,
    focusConfirm: false,
    backdrop: 'rgba(0, 0, 0, 0.5)', // Fondo semi-transparente
    customClass: {
        popup: 'swal2-custom-popup',
        confirmButton: 'btn-primary-custom',
        cancelButton: 'btn-secondary-custom',
        denyButton: 'btn-danger-custom',
        actions: 'swal-actions',
    },
    // Forzar actualización de clases al cambiar de tema
    didOpen: () => {
        // Verificar si estamos en dark mode y aplicar clases
        if (document.documentElement.classList.contains('dark')) {
            const popup = document.querySelector('.swal2-popup');
            if (popup) {
                popup.classList.add('dark');
            }
        }
    }
});

// Función helper para mostrar alertas
window.showAlert = function (icon, title, text, options = {}) {
    const defaultOptions = {
        icon,
        title,
        text,
        timer: defaultTimer, // Asegurar que tenga timer
        timerProgressBar: true,
    };

    // Asignar clase de botón según el tipo de alerta
    if (!options.customClass) {
        options.customClass = {};
    }

    if (!options.customClass.confirmButton) {
        switch (icon) {
            case 'success':
                options.customClass.confirmButton = 'swal-btn-success';
                break;
            case 'warning':
                options.customClass.confirmButton = 'swal-btn-warning';
                break;
            case 'error':
                options.customClass.confirmButton = 'swal-btn-danger';
                break;
            case 'info':
                options.customClass.confirmButton = 'swal-btn-primary';
                break;
            default:
                options.customClass.confirmButton = 'swal-btn-primary';
        }
    }

    return Swal.fire({ ...defaultOptions, ...options });
};

// Función helper para confirmaciones (NO se cierra sola)
window.showConfirm = function (title, text, onConfirm, options = {}) {
    return Swal.fire({
        icon: 'warning',
        title: title,
        text: text,
        showCancelButton: true,
        confirmButtonText: 'Sí, continuar',
        cancelButtonText: 'Cancelar',
        timer: 0, // IMPORTANTE: Las confirmaciones NO se cierran solas
        showConfirmButton: true,
        customClass: {
            confirmButton: 'swal-btn-danger',
            cancelButton: 'swal-btn-secondary',
            actions: 'swal-actions',
        },
        ...options,
    }).then((result) => {
        if (result.isConfirmed && onConfirm) {
            onConfirm();
        }
    });
};

window.Swal = Swal;

window.toggleDarkMode = function () {
    if (document.documentElement.classList.contains('dark')) {
        document.documentElement.classList.remove('dark');
        localStorage.setItem('theme', 'light');
    } else {
        document.documentElement.classList.add('dark');
        localStorage.setItem('theme', 'dark');
    }
};

if (localStorage.theme === 'dark' || (!('theme' in localStorage) && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
    document.documentElement.classList.add('dark');
} else {
    document.documentElement.classList.remove('dark');
}

import './avatar-crop';

// Avisos sin ver: toasts en la esquina, uno tras otro, unos segundos cada uno. Cada aviso sale una vez por sesión
// del navegador (no se repite al cambiar de pantalla); si sigue sin abrirse, vuelve a salir en la próxima sesión.
// Tocar uno lo abre (y queda visto). Lo demás sigue en la campana.
window.mostrarAvisos = function (avisos, urlCampana = null) {
    const CLAVE = 'avisos-mostrados';
    let mostrados = [];
    try { mostrados = JSON.parse(sessionStorage.getItem(CLAVE) || '[]'); } catch (e) { /* sin almacenamiento: se muestran */ }
    const nuevos = (avisos || []).filter((a) => !mostrados.includes(a.clave));
    if (!nuevos.length) return;
    try { sessionStorage.setItem(CLAVE, JSON.stringify([...mostrados, ...nuevos.map((a) => a.clave)])); } catch (e) { /* solo esta vez */ }
    const iconos = { critico: 'error', serio: 'warning', aviso: 'warning', info: 'info' };
    const MAXIMO = 3;
    const cola = nuevos.slice(0, MAXIMO);
    if (nuevos.length > MAXIMO) {
        cola.push({ nivel: 'info', etiqueta: 'Avisos', texto: `Y ${nuevos.length - MAXIMO} más en la campana.`, url: urlCampana });
    }
    const toast = Swal.mixin({
        toast: true, position: 'top-end', timer: 4500, timerProgressBar: true, showConfirmButton: false, showCloseButton: true,
        backdrop: false, customClass: { popup: 'swal2-custom-popup' },
        didOpen: (el) => {
            if (document.documentElement.classList.contains('dark')) el.classList.add('dark');
            el.addEventListener('mouseenter', Swal.stopTimer);
            el.addEventListener('mouseleave', Swal.resumeTimer);
        },
    });
    (async () => {
        for (const a of cola) {
            const resultado = await toast.fire({ icon: iconos[a.nivel] || 'info', title: a.etiqueta, text: a.texto,
                didRender: (el) => { if (a.url) { el.style.cursor = 'pointer'; el.addEventListener('click', (e) => { if (!e.target.closest('.swal2-close')) window.location = a.url; }); } } });
            if (resultado.dismiss === Swal.DismissReason.close) break;
        }
    })();
};
