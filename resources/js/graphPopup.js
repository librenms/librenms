import { createPopper } from '@popperjs/core';

const PERIODS = ['-1d', '-7d', '-30d', '-1y'];
const GRAPH_WIDTH = 300;
const GRAPH_HEIGHT = 150;
const POPUP_COLUMNS = 2;
const SHOW_DELAY = 100;
const HIDE_DELAY = 300;

function cleanParams(params) {
    const clean = {};
    for (const [key, value] of Object.entries(params)) {
        if (value !== null && value !== undefined) {
            clean[key] = value;
        }
    }

    return clean;
}

function renderPopupContent(container, config) {
    container.textContent = '';

    if (config.title) {
        const titleEl = document.createElement('div');
        titleEl.className = 'tw:opacity-90 tw:p-3 tw:mb-0 tw:border-b-2 tw:border-solid tw:border-gray-200 tw:dark:border-dark-gray-200 tw:rounded-t-lg';
        titleEl.textContent = config.title;
        container.appendChild(titleEl);
    }

    const bodyEl = document.createElement('div');
    bodyEl.className = 'tw:p-3';

    const legend = config.legend || 'no';
    const baseVars = config.vars && typeof config.vars === 'object' ? config.vars : {};
    const linkBaseVars = { ...baseVars };
    delete linkBaseVars.width;
    delete linkBaseVars.height;

    const gridEl = document.createElement('div');
    gridEl.className = 'tw:flex tw:flex-wrap';
    gridEl.style.width = `${GRAPH_WIDTH * POPUP_COLUMNS}px`;

    for (const from of PERIODS) {
        const a = document.createElement('a');
        a.className = 'tw:inline-block';
        a.href = window.route('graphs', {
            _query: cleanParams({
                type: config.type,
                from,
                ...linkBaseVars,
            }),
        });

        const img = document.createElement('img');
        img.className = 'graph-image';
        img.width = GRAPH_WIDTH;
        img.height = GRAPH_HEIGHT;
        img.loading = 'lazy';
        img.alt = config.type;
        img.src = window.route('graph', {
            _query: cleanParams({
                type: config.type,
                legend,
                absolute_size: 0,
                width: GRAPH_WIDTH,
                height: GRAPH_HEIGHT,
                from,
                ...baseVars,
            }),
        });

        a.appendChild(img);
        gridEl.appendChild(a);
    }

    bodyEl.appendChild(gridEl);
    container.appendChild(bodyEl);
}

export default function initGraphPopups() {
    let popupEl = null;
    let popperInstance = null;
    let activeTrigger = null;
    let renderedTrigger = null;
    let removalObserver = null;
    let showTimeout = null;
    let hideTimeout = null;

    function ensurePopupElement() {
        if (popupEl) {
            return popupEl;
        }

        popupEl = document.createElement('div');
        popupEl.className = 'tw:hidden tw:max-h-[calc(100vh-1rem)] tw:max-w-[calc(100vw-1rem)] tw:overflow-auto tw:bg-white! tw:dark:bg-dark-gray-300! tw:dark:text-white tw:border-2 tw:border-gray-200 tw:dark:border-dark-gray-200 tw:z-9999 tw:font-normal tw:leading-normal tw:text-sm tw:text-left tw:no-underline tw:rounded-lg';
        popupEl.style.position = 'fixed';

        popupEl.addEventListener('mouseenter', () => {
            clearTimeout(hideTimeout);
        });

        popupEl.addEventListener('mouseleave', () => {
            scheduleHide();
        });

        document.body.appendChild(popupEl);
        return popupEl;
    }

    function stopObservingRemoval() {
        if (removalObserver) {
            removalObserver.disconnect();
            removalObserver = null;
        }
    }

    function hideNow() {
        clearTimeout(showTimeout);
        clearTimeout(hideTimeout);
        stopObservingRemoval();

        if (popupEl) {
            popupEl.classList.add('tw:hidden');
            popupEl.classList.remove('tw:block');
        }

        if (popperInstance) {
            popperInstance.destroy();
            popperInstance = null;
        }

        if (renderedTrigger && !renderedTrigger.isConnected) {
            renderedTrigger = null;
        }

        activeTrigger = null;
    }

    function scheduleHide() {
        clearTimeout(showTimeout);
        clearTimeout(hideTimeout);
        hideTimeout = setTimeout(hideNow, HIDE_DELAY);
    }

    function scheduleShow(trigger) {
        clearTimeout(hideTimeout);
        clearTimeout(showTimeout);

        showTimeout = setTimeout(() => {
            if (!trigger.isConnected || typeof window.route !== 'function') {
                return;
            }

            let config;
            try {
                config = JSON.parse(trigger.dataset.graphPopup);
            } catch {
                return;
            }

            if (!config || !config.type) {
                return;
            }

            const el = ensurePopupElement();
            if (renderedTrigger !== trigger || !renderedTrigger.isConnected) {
                renderPopupContent(el, config);
                renderedTrigger = trigger;
            }
            activeTrigger = trigger;

            el.classList.remove('tw:hidden');
            el.classList.add('tw:block');

            if (popperInstance) {
                popperInstance.destroy();
            }

            popperInstance = createPopper(trigger, el, {
                placement: 'bottom',
                strategy: 'fixed',
                modifiers: [
                    { name: 'offset', options: { offset: [0, 8] } },
                    { name: 'preventOverflow', options: { rootBoundary: 'viewport', padding: 8 } },
                    { name: 'flip', options: { rootBoundary: 'viewport', padding: 8 } },
                ],
            });

            stopObservingRemoval();
            removalObserver = new MutationObserver(() => {
                if (activeTrigger && !activeTrigger.isConnected) {
                    hideNow();
                }
            });
            removalObserver.observe(document.body, { childList: true, subtree: true });

            window.dispatchEvent(new CustomEvent('librenms-popup-shown', { detail: trigger }));
        }, SHOW_DELAY);
    }

    document.addEventListener('mouseover', (e) => {
        const trigger = e.target?.closest?.('[data-graph-popup]');
        if (!trigger) {
            return;
        }

        if (e.relatedTarget && trigger.contains(e.relatedTarget)) {
            return;
        }

        scheduleShow(trigger);
    });

    document.addEventListener('mouseout', (e) => {
        const trigger = e.target?.closest?.('[data-graph-popup]');
        if (!trigger) {
            return;
        }

        if (e.relatedTarget && (trigger.contains(e.relatedTarget) || popupEl?.contains(e.relatedTarget))) {
            return;
        }

        scheduleHide();
    });

    document.addEventListener('click', (e) => {
        if (!activeTrigger) {
            return;
        }

        if (!activeTrigger.contains(e.target) && !popupEl?.contains(e.target)) {
            hideNow();
        }
    });

    window.addEventListener('librenms-popup-shown', (e) => {
        if (activeTrigger && e.detail !== activeTrigger) {
            hideNow();
        }
    });
}
