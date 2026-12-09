(function () {
    'use strict';

    const picker = document.getElementById('manual-device');
    if (!picker) {
        return;
    }

    const details = document.getElementById('matching-device-details');
    const status = document.getElementById('matching-device-status');
    const reason = document.getElementById('matching-device-reason');
    const computerLink = document.getElementById('matching-device-computer');
    const deviceSearch = document.getElementById('device-search');
    const deviceCount = document.getElementById('matching-device-count');
    const noDevices = document.getElementById('matching-no-devices');
    const statusFilters = Array.from(document.querySelectorAll('#matching-status-filters input[type="checkbox"]'));
    const deviceOptions = Array.from(picker.options).slice(1).map(option => ({
        option,
        searchText: option.dataset.search.toLowerCase(),
    }));
    const linkedComputer = document.getElementById('matching-linked-computer');
    const linkDevice = document.getElementById('matching-link-device');
    const computerFields = document.getElementById('matching-computer-fields');
    const computerPicker = document.getElementById('manual-computer');
    const computerSearch = document.getElementById('computer-search');
    const computerOptions = computerPicker ? Array.from(computerPicker.options).slice(1) : [];
    const computerHint = document.getElementById('matching-computer-hint');
    const computerEmpty = document.getElementById('matching-no-computers');
    const deviceActions = document.getElementById('matching-device-actions');
    const actions = document.querySelectorAll('[data-matching-action]');
    const refreshLink = document.getElementById('matching-refresh');
    let keepSelection = picker.dataset.keepSelection === '1' ? picker.selectedOptions[0] : null;
    let filterTimer;

    function replaceChoices(select, choices) {
        const selected = select.value;
        const fragment = document.createDocumentFragment();
        choices.forEach(option => fragment.append(option));
        select.length = 1;
        select.append(fragment);
        select.value = choices.some(option => option.value === selected) ? selected : '';
    }

    function checkedStatuses() {
        return statusFilters.filter(input => input.checked).map(input => input.value);
    }

    function filterDevices() {
        const term = deviceSearch.value.trim().toLowerCase();
        const statuses = checkedStatuses();
        const matches = deviceOptions
            .filter(entry => statuses.includes(entry.option.dataset.statusKey) && entry.searchText.includes(term))
            .map(entry => entry.option);
        deviceCount.textContent = matches.length;
        if (keepSelection && !matches.includes(keepSelection)) {
            matches.push(keepSelection);
        }
        replaceChoices(picker, matches);
        picker.disabled = matches.length === 0;
        noDevices.hidden = !picker.disabled;
        noDevices.textContent = statuses.length === 0 ? noDevices.dataset.noStatuses : noDevices.dataset.noMatches;
        showSelectedDevice();
    }

    function filterComputers() {
        const term = computerSearch.value.trim().toLowerCase();
        replaceChoices(computerPicker, computerOptions.filter(option => option.textContent.toLowerCase().includes(term)));
        showSelectedDevice();
    }

    function showSelectedDevice() {
        const option = picker.selectedOptions[0];
        const selected = Boolean(option?.value);
        const data = selected ? option.dataset : {};
        const availableActions = (data.actions ?? '').split(' ');

        details.hidden = !selected;
        status.textContent = data.status ?? '';
        reason.textContent = data.reason ?? '';
        computerLink.textContent = data.computerName ?? '';
        computerLink.hidden = !data.computerUrl;
        if (data.computerUrl) {
            computerLink.href = data.computerUrl;
        } else {
            computerLink.removeAttribute('href');
        }

        if (deviceActions) {
            deviceActions.hidden = !data.actions;
        }
        actions.forEach(button => {
            const available = availableActions.includes(button.value);
            button.hidden = !available;
            button.disabled = !available;
        });

        if (linkedComputer) {
            linkedComputer.value = data.linkedComputerId ?? '0';
            const canLink = selected && linkedComputer.value === '0';
            computerFields.disabled = !canLink;
            computerHint.hidden = canLink;
            computerHint.textContent = selected ? computerHint.dataset.linked : computerHint.dataset.chooseDevice;
            computerEmpty.hidden = !canLink || computerPicker.options.length > 1;
            linkDevice.disabled = !canLink || !computerPicker.value;
        }
    }

    function preserveFilters(url) {
        const target = new URL(url, document.baseURI);
        target.search = new URLSearchParams({
            filters_applied: '1',
            search: deviceSearch.value.trim(),
            computer_search: computerSearch?.value.trim() ?? '',
            selected_device: picker.value,
            sort: picker.dataset.sort,
        });
        checkedStatuses().forEach(statusKey => target.searchParams.append('statuses[]', statusKey));
        return target;
    }

    deviceSearch.addEventListener('input', () => {
        keepSelection = null;
        clearTimeout(filterTimer);
        filterTimer = setTimeout(filterDevices, 120);
    });
    statusFilters.forEach(input => input.addEventListener('change', () => {
        keepSelection = null;
        clearTimeout(filterTimer);
        filterDevices();
    }));
    picker.addEventListener('change', () => {
        if (computerPicker) {
            computerPicker.value = '';
        }
        showSelectedDevice();
    });
    computerSearch?.addEventListener('input', filterComputers);
    computerPicker?.addEventListener('change', showSelectedDevice);

    document.querySelectorAll('[data-matching-form]').forEach(form => form.addEventListener('submit', () => {
        // A submit button named "action" shadows the form's action property.
        const target = preserveFilters(form.getAttribute('action'));
        form.setAttribute('action', target.href);
    }));
    refreshLink?.addEventListener('click', () => {
        const target = preserveFilters(refreshLink.href);
        target.searchParams.set('refresh', '1');
        refreshLink.href = target;
    });

    filterDevices();
    if (computerPicker) {
        filterComputers();
    }
})();
