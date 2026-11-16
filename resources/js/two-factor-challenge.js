import '../css/two-factor-challenge.css';

const codePanel = document.querySelector('#code-panel');
const recoveryPanel = document.querySelector('#recovery-panel');
const codeInput = document.querySelector('#code');
const recoveryInput = document.querySelector('#recovery_code');
const modeButtons = document.querySelectorAll('[data-challenge-mode]');

function selectMode(mode) {
    const isRecoveryMode = mode === 'recovery';

    codePanel.hidden = isRecoveryMode;
    recoveryPanel.hidden = !isRecoveryMode;
    codeInput.disabled = isRecoveryMode;
    codeInput.required = !isRecoveryMode;
    recoveryInput.disabled = !isRecoveryMode;
    recoveryInput.required = isRecoveryMode;

    modeButtons.forEach((button) => {
        const isActive = button.dataset.challengeMode === mode;

        button.classList.toggle('is-active', isActive);
        button.setAttribute('aria-pressed', String(isActive));
    });

    (isRecoveryMode ? recoveryInput : codeInput).focus();
}

modeButtons.forEach((button) => {
    button.addEventListener('click', () => selectMode(button.dataset.challengeMode));
});
