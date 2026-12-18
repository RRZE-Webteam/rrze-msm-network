'use strict';

/*
 * Admin script of RRZE MSM Network, loaded only on the settings tabs of the
 * plugin. Keeps the visible "On"/"Off" text of the switch in step with the
 * checkbox, and asks before buttons with data-confirm (reject, remove, new
 * key) send their form. Without JavaScript the text shows the saved state
 * and the buttons send without asking; everything else works.
 */

const switchSelector = '.rrze-msm-network-switch__input';
const stateSelector = '.rrze-msm-network-switch__state';

const updateSwitchState = (input) => {
    const label = input.closest('.rrze-msm-network-switch');
    const state = label ? label.querySelector(stateSelector) : null;

    if (!state) {
        return;
    }

    state.textContent = input.checked ? state.dataset.on : state.dataset.off;
};

const handleSwitchChange = (event) => {
    updateSwitchState(event.currentTarget);
};

const registerSwitch = (input) => {
    input.addEventListener('change', handleSwitchChange);
    updateSwitchState(input);
};

const confirmSelector = 'button[data-confirm]';

const handleConfirmClick = (event) => {
    // eslint-disable-next-line no-alert -- Native, accessible confirmation of a destructive action.
    if (!window.confirm(event.currentTarget.dataset.confirm)) {
        event.preventDefault();
    }
};

const registerConfirm = (button) => {
    button.addEventListener('click', handleConfirmClick);
};

const initSwitches = () => {
    document.querySelectorAll(switchSelector).forEach(registerSwitch);
    document.querySelectorAll(confirmSelector).forEach(registerConfirm);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initSwitches);
} else {
    initSwitches();
}
