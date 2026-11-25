import {bindYearFilter, bindYearRangeFilter} from "./filters/year_filter.js";
import {refreshResults} from "./filters/ajax_results.js";
import {openFilter} from "./filters/dropdowns.js";
import {initEncoursFilters} from "./filters/encours.js";
import {initSuiviFilters} from "./filters/suivi.js";
import {initPanelTools} from "./filters/panels.js";
import {destroyMobileFiltersDrawer, initMobileFiltersDrawer} from "./filters/mobile_drawer.js";

function initFiltersUi() {
    const filtersRoot = document.querySelector('.sidenav');
    if (!(filtersRoot instanceof HTMLElement)) return;
    if (filtersRoot.dataset.filtersInit === '1') return;
    filtersRoot.dataset.filtersInit = '1';

    filtersRoot.querySelectorAll('.dropdown-toggle').forEach((el) => {
        if (!(el instanceof HTMLElement)) return;
        el.addEventListener('click', () => openFilter(el));
    });

    const form = filtersRoot.querySelector('.filter-form');
    if (!(form instanceof HTMLFormElement)) return;

    if (form.hasAttribute('data-consultation-filters')) {
        const lavageCount = form.querySelector('[data-lavage-count]');
        const refreshConsultation = () => {
            const selected = form.querySelectorAll('input[name="lavages[]"]:checked').length;
            if (lavageCount) lavageCount.textContent = selected ? ` (${selected})` : '';
            if (form.querySelector('input[name="station"]:checked')) void refreshResults(form);
        };
        form.addEventListener('change', refreshConsultation);
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            refreshConsultation();
        });
        return;
    }

    const currentRoute = String(form.dataset.currentRoute ?? '');

    bindYearFilter(form);
    if (currentRoute === 'app_encours_bancaires') {
        bindYearRangeFilter(form);
    }
    initSuiviFilters(form, currentRoute);
    initEncoursFilters(filtersRoot, form, currentRoute);
}

function bootstrapFiltersUi() {
    initMobileFiltersDrawer();
    initFiltersUi();
    initPanelTools();
}

document.addEventListener('DOMContentLoaded', bootstrapFiltersUi);
document.addEventListener('turbo:load', bootstrapFiltersUi);
document.addEventListener('turbo:before-cache', destroyMobileFiltersDrawer);
document.addEventListener('suivi:results-updated', initPanelTools);
