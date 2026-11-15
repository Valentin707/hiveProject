import '../css/applications.css';

document.querySelectorAll('[data-open-application-modal]').forEach((button) => {
    button.addEventListener('click', () => {
        const modal = document.getElementById(button.dataset.openApplicationModal);

        if (modal instanceof HTMLDialogElement) {
            modal.showModal();
            modal.querySelector('input:not([type="hidden"]), select')?.focus();
        }
    });
});

document.querySelectorAll('[data-close-application-modal]').forEach((button) => {
    button.addEventListener('click', () => {
        button.closest('dialog')?.close();
    });
});

document.querySelectorAll('[data-application-modal][data-open-on-load="true"]').forEach((modal) => {
    if (modal instanceof HTMLDialogElement) {
        modal.showModal();
        modal.querySelector('input:not([type="hidden"]), select')?.focus();
    }
});

document.querySelectorAll('[data-application-modal]').forEach((modal) => {
    modal.addEventListener('click', (event) => {
        if (event.target === modal) {
            modal.close();
        }
    });
});

const autoGenerateClient = document.querySelector('[data-auto-generate-client]');

if (autoGenerateClient instanceof HTMLInputElement) {
    const redirectField = document.querySelector('[data-generated-client-field]');
    const manualClientField = document.querySelector('[data-manual-client-field]');
    const redirectInput = redirectField?.querySelector('input');
    const manualClientSelect = manualClientField?.querySelector('select');

    const updateClientFields = () => {
        const shouldGenerateClient = autoGenerateClient.checked;

        if (redirectField instanceof HTMLElement) {
            redirectField.hidden = ! shouldGenerateClient;
        }

        if (manualClientField instanceof HTMLElement) {
            manualClientField.hidden = shouldGenerateClient;
        }

        if (redirectInput instanceof HTMLInputElement) {
            redirectInput.disabled = ! shouldGenerateClient;
        }

        if (manualClientSelect instanceof HTMLSelectElement) {
            manualClientSelect.disabled = shouldGenerateClient;
        }
    };

    autoGenerateClient.addEventListener('change', updateClientFields);
    updateClientFields();
}

document.querySelectorAll('[data-copy-env]').forEach((button) => {
    button.addEventListener('click', async () => {
        const envBlock = document.getElementById(button.dataset.copyEnv);
        const feedback = document.querySelector('[data-copy-env-feedback]');

        if (! envBlock) {
            return;
        }

        try {
            await navigator.clipboard.writeText(envBlock.textContent || '');
            button.textContent = 'Copied';

            if (feedback instanceof HTMLElement) {
                feedback.textContent = 'Environment credentials copied.';
            }
        } catch {
            if (feedback instanceof HTMLElement) {
                feedback.textContent = 'Clipboard unavailable. Select and copy the environment block above.';
            }
        }
    });
});

document.querySelectorAll('[data-confirm-delete]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        const applicationName = form.dataset.applicationName || 'this application';

        if (! window.confirm(`Delete ${applicationName} from the registry?`)) {
            event.preventDefault();
        }
    });
});

document.querySelectorAll('[data-confirm-secret-rotation]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        const applicationName = form.dataset.applicationName || 'this application';

        if (! window.confirm(`Rotate the OAuth client secret for ${applicationName}? The current client secret will stop working.`)) {
            event.preventDefault();
        }
    });
});
