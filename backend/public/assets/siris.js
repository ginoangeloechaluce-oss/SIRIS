'use strict';

/*
 * SIRIS browser client.
 *
 * The browser presents data and collects user input.
 * Laravel remains responsible for authentication, validation,
 * authorization, workflow rules, and database transactions.
 */

class ApiError extends Error {
    constructor(message, status = 0) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
    }
}

const $ = (id) => document.getElementById(id);

const loginPanel = $('login-panel');
const dashboardPanel = $('dashboard-panel');
const loginForm = $('login-form');
const loginButton = $('login-button');
const loginError = $('login-error');

const dashboardError = $('dashboard-error');
const workspaceNotice = $('workspace-notice');

const requesterWorkspace = $('requester-workspace');
const restrictedWorkspace = $('restricted-workspace');
const custodianWorkspace = $('custodian-workspace');

const profileName = $('profile-name');
const profileEmail = $('profile-email');
const profileRole = $('profile-role');

const logoutButton = $('logout-button');

const catalogGrid = $('catalog-grid');
const requestForm = $('request-form');
const requestPurpose = $('request-purpose');
const selectedItemsContainer = $('selected-items');
const submitRequestButton = $('submit-request-button');
const cancelRevisionButton = $('cancel-revision-button');
const revisionNote = $('revision-note');
const draftCount = $('draft-count');

const historyList = $('history-list');
const historyPageLabel = $('history-page-label');
const historyPrevious = $('history-prev');
const historyNext = $('history-next');
const requestDetails = $('request-details');

const roleLabels = {
    requester: 'Requester',
    inventory_custodian: 'Inventory Custodian',
    system_admin: 'System Administrator',
};

const statusLabels = {
    pending: 'Pending',
    released: 'Released',
    rejected: 'Rejected',
    returned_for_revision: 'Returned for revision',
};

const state = {
    user: null,
    catalog: [],
    draftItems: [],
    editingRequestId: null,
    historyPage: 1,
    historyMeta: null,
    saving: false,
};

function element(tag, className = '', text = '') {
    const node = document.createElement(tag);

    if (className) {
        node.className = className;
    }

    if (text !== null && text !== undefined) {
        node.textContent = String(text);
    }

    return node;
}

function readCookie(name) {
    const prefix = `${name}=`;

    const cookie = document.cookie
        .split(';')
        .map((part) => part.trim())
        .find((part) => part.startsWith(prefix));

    return cookie
        ? decodeURIComponent(cookie.slice(prefix.length))
        : '';
}

function setError(message = '') {
    dashboardError.textContent = message;
    dashboardError.hidden = !message;
}

function setLoginError(message = '') {
    loginError.textContent = message;
    loginError.hidden = !message;
}

function setNotice(message = '', type = 'success') {
    workspaceNotice.textContent = message;
    workspaceNotice.className = `alert alert-${type}`;
    workspaceNotice.hidden = !message;
}

async function requestJson(url, options = {}) {
    const method = (options.method || 'GET').toUpperCase();
    const headers = new Headers(options.headers || {});

    headers.set('Accept', 'application/json');

    if (options.body && !headers.has('Content-Type')) {
        headers.set('Content-Type', 'application/json');
    }

    const changesServerState = ['POST', 'PUT', 'PATCH', 'DELETE']
        .includes(method);

    if (changesServerState) {
        const csrfToken = readCookie('XSRF-TOKEN');

        if (!csrfToken) {
            throw new ApiError(
                'The CSRF cookie is missing. Refresh the page and try again.'
            );
        }

        headers.set('X-XSRF-TOKEN', csrfToken);
    }

    let response;

    try {
        response = await fetch(url, {
            ...options,
            method,
            headers,
            credentials: 'same-origin',
        });
    } catch {
        throw new ApiError(
            'Cannot reach SIRIS. Check that the application is running.'
        );
    }

    const payload = await response.json().catch(() => null);

    if (!response.ok) {
        if (response.status >= 500) {
            throw new ApiError(
                'SIRIS encountered a server error. Check the server logs.',
                response.status
            );
        }

        let validationMessage = null;

        if (payload?.errors && typeof payload.errors === 'object') {
            for (const value of Object.values(payload.errors)) {
                const messages = Array.isArray(value) ? value : [value];

                validationMessage = messages.find(
                    (message) => typeof message === 'string'
                );

                if (validationMessage) {
                    break;
                }
            }
        }

        throw new ApiError(
            validationMessage ||
            payload?.message ||
            `The request failed with HTTP ${response.status}.`,
            response.status
        );
    }

    return payload;
}

async function refreshCsrfCookie() {
    let response;

    try {
        response = await fetch('/sanctum/csrf-cookie', {
            method: 'GET',
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
    } catch {
        throw new ApiError(
            'Cannot reach the CSRF endpoint. Check that SIRIS is running.'
        );
    }

    if (!response.ok) {
        throw new ApiError(
            `Could not initialize the login session (HTTP ${response.status}).`,
            response.status
        );
    }
}

function showLogin(message = '') {
    state.user = null;

    document.body.classList.remove('dashboard-active');

    loginPanel.hidden = false;
    dashboardPanel.hidden = true;

    setLoginError(message);
    setError('');
    setNotice('');

    loginButton.disabled = false;
    loginButton.textContent = 'Sign in';
}


/* ---------------------- System Administrator ---------------------- */

const adminState = {
    page: 1,
    lastPage: 1,
    searchTimer: null,
    initialized: false,
};

function adminRoleLabel(role) {
    return ({
        requester: 'Requester',
        inventory_custodian: 'Inventory Custodian',
        system_admin: 'System Administrator',
    })[role] || role || 'Unknown';
}

function adminActionButton(label, className, action, disabled = false) {
    const button = element('button', className, label);
    button.type = 'button';
    button.dataset.adminAction = action;
    button.disabled = disabled;
    return button;
}

async function loadAdminUsers(page = 1) {
    const container = $('admin-user-list');
    container.replaceChildren(element('p', 'empty-state', 'Loading accounts...'));

    const params = new URLSearchParams({
        page: String(page),
        per_page: '20',
    });

    const search = $('admin-user-search').value.trim();
    const role = $('admin-role-filter').value;
    const active = $('admin-status-filter').value;

    if (search) params.set('search', search);
    if (role) params.set('role', role);
    if (active !== '') params.set('is_active', active);

    try {
        const payload = await requestJson(`/api/admin/users?${params.toString()}`);
        const users = Array.isArray(payload?.data) ? payload.data : [];
        const meta = payload?.meta || {};

        adminState.page = Number(meta.current_page) || page;
        adminState.lastPage = Number(meta.last_page) || 1;

        $('admin-users-page-label').textContent =
            `Page ${adminState.page} of ${adminState.lastPage} · ${Number(meta.total) || 0} accounts`;
        $('admin-users-previous').disabled = adminState.page <= 1;
        $('admin-users-next').disabled = adminState.page >= adminState.lastPage;

        if (!users.length) {
            container.replaceChildren(element('p', 'empty-state', 'No accounts found.'));
            return;
        }

        const wrap = element('div', 'details-table-wrap');
        const table = element('table', 'details-table');
        const thead = document.createElement('thead');
        const headingRow = document.createElement('tr');

        ['Name / Email', 'Role', 'Status', 'Actions'].forEach((label) => {
            headingRow.append(element('th', '', label));
        });

        thead.append(headingRow);
        const tbody = document.createElement('tbody');

        users.forEach((user) => {
            const row = document.createElement('tr');
            const identity = document.createElement('td');
            identity.append(element('strong', '', user.name || 'Unnamed user'));
            identity.append(document.createElement('br'));
            identity.append(element('small', '', user.email || ''));

            const roleCell = element('td', '', adminRoleLabel(user.role));
            const statusCell = element(
                'td', '', user.is_active ? 'Active' : 'Inactive'
            );
            const actions = element('td');
            actions.append(adminActionButton(
                'Edit', 'button button-secondary button-small', 'edit'
            ));
            actions.append(document.createTextNode(' '));

            const isSelf = Number(user.id) === Number(state.user?.id);
            const statusButton = adminActionButton(
                user.is_active ? 'Deactivate' : 'Activate',
                'button button-secondary button-small',
                'status',
                isSelf
            );
            statusButton.title = isSelf
                ? 'You cannot change your own account status here.'
                : '';
            actions.append(statusButton);

            row.append(identity, roleCell, statusCell, actions);
            row.dataset.userId = String(user.id);
            row.dataset.userName = user.name || '';
            row.dataset.userEmail = user.email || '';
            row.dataset.userRole = user.role || '';
            row.dataset.userActive = user.is_active ? '1' : '0';
            tbody.append(row);
        });

        table.append(thead, tbody);
        wrap.append(table);
        container.replaceChildren(wrap);
    } catch (error) {
        container.replaceChildren(element('p', 'empty-state', 'Could not load accounts.'));
        setNotice(error.message || 'Could not load accounts.', 'error');
    }
}

function resetAdminForm() {
    $('admin-user-form').reset();
    $('admin-edit-user-id').value = '';
    $('admin-form-heading').textContent = 'Create account';
    $('admin-user-save').textContent = 'Create account';
    $('admin-user-password').required = true;
    $('admin-user-password-confirmation').required = true;
    $('admin-password-group').hidden = false;
    $('admin-confirm-password-group').hidden = false;
    $('admin-user-cancel').hidden = true;
}

function initializeAdminWorkspace() {
    if (!adminState.initialized) {
        adminState.initialized = true;

        $('admin-refresh-users').addEventListener('click', () => loadAdminUsers(1));
        $('admin-users-previous').addEventListener('click', () => {
            if (adminState.page > 1) loadAdminUsers(adminState.page - 1);
        });
        $('admin-users-next').addEventListener('click', () => {
            if (adminState.page < adminState.lastPage) loadAdminUsers(adminState.page + 1);
        });

        const filterChanged = () => loadAdminUsers(1);
        $('admin-role-filter').addEventListener('change', filterChanged);
        $('admin-status-filter').addEventListener('change', filterChanged);
        $('admin-user-search').addEventListener('input', () => {
            clearTimeout(adminState.searchTimer);
            adminState.searchTimer = setTimeout(filterChanged, 300);
        });

        $('admin-user-list').addEventListener('click', async (event) => {
            const button = event.target.closest('button[data-admin-action]');
            if (!button) return;

            const row = button.closest('tr[data-user-id]');
            if (!row) return;

            const user = {
                id: Number(row.dataset.userId),
                name: row.dataset.userName,
                email: row.dataset.userEmail,
                role: row.dataset.userRole,
                is_active: row.dataset.userActive === '1',
            };

            if (button.dataset.adminAction === 'edit') {
                $('admin-edit-user-id').value = String(user.id);
                $('admin-user-name').value = user.name;
                $('admin-user-email').value = user.email;
                $('admin-user-role').value = user.role;
                $('admin-form-heading').textContent = `Edit account: ${user.name}`;
                $('admin-user-save').textContent = 'Save changes';
                $('admin-user-password').required = false;
                $('admin-user-password-confirmation').required = false;
                $('admin-password-group').hidden = true;
                $('admin-confirm-password-group').hidden = true;
                $('admin-user-cancel').hidden = false;
                $('admin-user-name').focus();
                return;
            }

            if (button.dataset.adminAction === 'status') {
                const action = user.is_active ? 'deactivate' : 'activate';
                if (!window.confirm(`${action[0].toUpperCase() + action.slice(1)} ${user.name}'s account?`)) {
                    return;
                }

                button.disabled = true;
                try {
                    const payload = await requestJson(
                        `/api/admin/users/${user.id}/status`,
                        {
                            method: 'PATCH',
                            body: JSON.stringify({ is_active: !user.is_active }),
                        }
                    );
                    setNotice(payload?.message || 'Account status updated.');
                    await loadAdminUsers(adminState.page);
                } catch (error) {
                    setNotice(error.message || 'Could not update account status.', 'error');
                    button.disabled = false;
                }
            }
        });

        $('admin-user-cancel').addEventListener('click', resetAdminForm);

        $('admin-user-form').addEventListener('submit', async (event) => {
            event.preventDefault();

            const id = $('admin-edit-user-id').value;
            const name = $('admin-user-name').value.trim();
            const email = $('admin-user-email').value.trim();
            const role = $('admin-user-role').value;
            const password = $('admin-user-password').value;
            const confirmation = $('admin-user-password-confirmation').value;

            if (!id && password !== confirmation) {
                setNotice('The passwords do not match.', 'error');
                return;
            }

            if (!id && password.length < 12) {
                setNotice('The password must contain at least 12 characters.', 'error');
                return;
            }

            const body = { name, email, role };
            if (!id) {
                body.password = password;
                body.password_confirmation = confirmation;
            }

            const saveButton = $('admin-user-save');
            saveButton.disabled = true;

            try {
                const payload = await requestJson(
                    id ? `/api/admin/users/${id}` : '/api/admin/users',
                    {
                        method: id ? 'PATCH' : 'POST',
                        body: JSON.stringify(body),
                    }
                );

                setNotice(payload?.message || (id
                    ? 'Account updated successfully.'
                    : 'Account created successfully.'));
                resetAdminForm();
                await loadAdminUsers(id ? adminState.page : 1);
            } catch (error) {
                setNotice(error.message || 'Could not save the account.', 'error');
            } finally {
                saveButton.disabled = false;
            }
        });
    }

    resetAdminForm();
    loadAdminUsers(1);
}

function showDashboard(user) {
    state.user = user;

    loginPanel.hidden = true;
    dashboardPanel.hidden = false;

    document.body.classList.add('dashboard-active');

    profileName.textContent = user.name || 'SIRIS user';
    profileEmail.textContent = user.email || '';
    profileRole.textContent = roleLabels[user.role] || user.role || 'Unassigned';

    setLoginError('');
    setError('');
    setNotice('');

    const isRequester = user.role === 'requester';
    const isCustodian = user.role === 'inventory_custodian';
    const isAdmin = user.role === 'system_admin';

    requesterWorkspace.hidden = !isRequester;
    custodianWorkspace.hidden = !isCustodian;
    restrictedWorkspace.hidden = !isAdmin;

    if (isCustodian) {
        switchCustodianView('inventory');
        return;
    }

    if (isAdmin) {
        initializeAdminWorkspace();
        return;
    }

    if (!isRequester) {
        restrictedWorkspace.hidden = false;
        $('restricted-heading').textContent =
            `${roleLabels[user.role] || 'Account'} signed in`;
        return;
    }

    state.editingRequestId = null;
    state.draftItems = [];

    requestForm.reset();
    revisionNote.hidden = true;
    cancelRevisionButton.hidden = true;

    renderDraftItems();
    switchView('catalog-view');

    loadCatalog();
    loadMyRequests(1);
}

async function loadCurrentUser() {
    const user = await requestJson('/api/user');

    if (!user || !user.id || !user.role) {
        throw new ApiError(
            'The authenticated-user endpoint returned an unexpected response.'
        );
    }

    showDashboard(user);

    return user;
}

function formatDate(value) {
    if (!value) {
        return '—';
    }

    const date = new Date(value);

    return Number.isNaN(date.getTime())
        ? String(value)
        : date.toLocaleString();
}

function formatStatus(status) {
    return statusLabels[status] || status || 'Unknown';
}

function statusBadge(status) {
    const validStatuses = Object.keys(statusLabels);
    const cssStatus = validStatuses.includes(status) ? status : 'unknown';

    return element(
        'span',
        `status-badge status-${cssStatus}`,
        formatStatus(status)
    );
}

function switchView(viewId) {
    document.querySelectorAll('.workspace-view').forEach((view) => {
        view.hidden = view.id !== viewId;
    });

    document.querySelectorAll('.nav-button').forEach((button) => {
        const active = button.dataset.view === viewId;

        button.classList.toggle('is-active', active);
        button.setAttribute('aria-current', active ? 'page' : 'false');
    });

    setError('');

    if (viewId !== 'history-view') {
        requestDetails.hidden = true;
    }
}

document.querySelectorAll('.nav-button').forEach((button) => {
    button.addEventListener('click', () => {
        switchView(button.dataset.view);

        if (button.dataset.view === 'history-view') {
            loadMyRequests(1);
        }
    });
});

/* ------------------------- Supply catalog ------------------------- */

async function loadCatalog() {
    catalogGrid.replaceChildren(
        element('p', 'empty-state', 'Loading supply catalog...')
    );

    try {
        const payload = await requestJson('/api/catalog');

        state.catalog = Array.isArray(payload?.data)
            ? payload.data
            : [];

        renderCatalog();
    } catch (error) {
        catalogGrid.replaceChildren(
            element('p', 'empty-state', 'Could not load the supply catalog.')
        );

        setError(error.message);
    }
}

function renderCatalog() {
    catalogGrid.replaceChildren();

    if (state.catalog.length === 0) {
        catalogGrid.append(
            element(
                'p',
                'empty-state',
                'No active supplies are currently listed in the catalog.'
            )
        );

        return;
    }

    for (const item of state.catalog) {
        const card = element('article', 'catalog-card');
        const title = element('h4', '', item.name || 'Unnamed supply');

        const stockNumber = element(
            'div',
            'stock-number',
            `Stock No. ${item.stock_no || '—'}`
        );

        const description = element(
            'p',
            'catalog-description',
            item.description || 'No additional description.'
        );

        const meta = element('div', 'catalog-meta');

        meta.append(
            element(
                'span',
                'unit-label',
                `Unit: ${item.unit_of_measure || 'Not specified'}`
            )
        );

        meta.append(
            element(
                'span',
                `availability-badge ${
                    item.is_available ? 'availability-yes' : 'availability-no'
                }`,
                item.is_available
                    ? 'Stock available'
                    : 'No stock currently recorded'
            )
        );

        const quantityLabel = element('label');
        quantityLabel.textContent = 'Quantity requested';

        const quantityInput = element('input');
        quantityInput.type = 'number';
        quantityInput.min = '0.01';
        quantityInput.step = '0.01';
        quantityInput.value = '1';
        quantityInput.required = true;
        quantityInput.setAttribute(
            'aria-label',
            `Quantity requested for ${item.name}`
        );

        const quantityEntry = element('div', 'quantity-entry');
        quantityEntry.append(quantityLabel, quantityInput);

        const addButton = element(
            'button',
            'button button-primary button-full',
            'Add to request'
        );

        addButton.type = 'button';

        addButton.addEventListener('click', () => {
            const quantity = Number(quantityInput.value);

            if (!Number.isFinite(quantity) || quantity <= 0) {
                setError('Enter a quantity greater than zero.');
                quantityInput.focus();
                return;
            }

            const existing = state.draftItems.find(
                (draft) => draft.inventory_item_id === Number(item.id)
            );

            if (existing) {
                existing.quantity_requested = quantity;

                setNotice(
                    `Updated the requested quantity for ${item.name}.`
                );
            } else {
                state.draftItems.push({
                    inventory_item_id: Number(item.id),
                    quantity_requested: quantity,
                    remarks: '',
                    catalogItem: item,
                });

                setNotice(`${item.name} added to your request.`);
            }

            setError('');
            renderDraftItems();
        });

        card.append(
            title,
            stockNumber,
            description,
            meta,
            quantityEntry,
            addButton
        );

        if (!item.is_available) {
            card.append(
                element(
                    'p',
                    'section-note',
                    'You may still request this item. The custodian will verify stock before release.'
                )
            );
        }

        catalogGrid.append(card);
    }
}

$('refresh-catalog').addEventListener('click', loadCatalog);

/* -------------------------- Draft request ------------------------- */

function updateDraftCount() {
    draftCount.textContent = String(state.draftItems.length);
}

function updateSubmitButton() {
    const purpose = requestPurpose.value.trim();

    const validQuantities = state.draftItems.every((item) => {
        const quantity = Number(item.quantity_requested);

        return Number.isFinite(quantity) && quantity > 0;
    });

    submitRequestButton.disabled =
        state.saving ||
        purpose.length === 0 ||
        state.draftItems.length === 0 ||
        !validQuantities;
}

function renderDraftItems() {
    selectedItemsContainer.replaceChildren();

    if (state.draftItems.length === 0) {
        selectedItemsContainer.append(
            element(
                'p',
                'empty-state',
                'No supplies selected yet. Open the catalog to add items.'
            )
        );
    }

    for (const draft of state.draftItems) {
        const row = element('article', 'draft-item');
        const information = element('div');

        information.append(
            element(
                'h4',
                '',
                draft.catalogItem.name || 'Unnamed supply'
            ),
            element(
                'p',
                '',
                `Stock No. ${draft.catalogItem.stock_no || '—'} · ${
                    draft.catalogItem.unit_of_measure || 'Unit not specified'
                }`
            )
        );

        const controls = element('div', 'draft-controls');

        const quantityLabel = element('label', '', 'Quantity');

        const quantityInput = element('input', 'draft-field');
        quantityInput.type = 'number';
        quantityInput.min = '0.01';
        quantityInput.step = '0.01';
        quantityInput.value = String(draft.quantity_requested);
        quantityInput.required = true;

        quantityInput.addEventListener('input', () => {
            draft.quantity_requested = quantityInput.value;
            updateSubmitButton();
        });

        quantityLabel.append(quantityInput);

        const remarksLabel = element('label', '', 'Item remarks (optional)');

        const remarksInput = element('input', 'draft-field');
        remarksInput.type = 'text';
        remarksInput.maxLength = 2000;
        remarksInput.placeholder = 'Optional remarks';
        remarksInput.value = draft.remarks || '';

        remarksInput.addEventListener('input', () => {
            draft.remarks = remarksInput.value;
        });

        remarksLabel.append(remarksInput);

        const removeButton = element(
            'button',
            'remove-item-button',
            'Remove item'
        );

        removeButton.type = 'button';

        removeButton.addEventListener('click', () => {
            state.draftItems = state.draftItems.filter(
                (item) => item !== draft
            );

            renderDraftItems();
        });

        controls.append(quantityLabel, remarksLabel, removeButton);
        row.append(information, controls);

        selectedItemsContainer.append(row);
    }

    updateDraftCount();
    updateSubmitButton();
}

requestPurpose.addEventListener('input', updateSubmitButton);

$('request-form').addEventListener('submit', async (event) => {
    event.preventDefault();

    setError('');

    const purpose = requestPurpose.value.trim();

    if (!purpose) {
        setError('Enter the purpose of the request.');
        return;
    }

    if (state.draftItems.length === 0) {
        setError('Add at least one supply before submitting.');
        return;
    }

    const items = state.draftItems.map((item) => ({
        inventory_item_id: item.inventory_item_id,
        quantity_requested: Number(item.quantity_requested),
        remarks: item.remarks.trim() || null,
    }));

    if (items.some((item) =>
        !Number.isFinite(item.quantity_requested) ||
        item.quantity_requested <= 0
    )) {
        setError('All requested quantities must be greater than zero.');
        return;
    }

    const isRevision = state.editingRequestId !== null;

    const url = isRevision
        ? `/api/requests/${state.editingRequestId}`
        : '/api/requests';

    const method = isRevision ? 'PATCH' : 'POST';

    state.saving = true;
    submitRequestButton.disabled = true;
    submitRequestButton.textContent = isRevision
        ? 'Resubmitting...'
        : 'Submitting...';

    try {
        const result = await requestJson(url, {
            method,
            body: JSON.stringify({ purpose, items }),
        });

        const requestNumber = result?.data?.request_number;

        state.editingRequestId = null;
        state.draftItems = [];
        requestForm.reset();

        revisionNote.hidden = true;
        cancelRevisionButton.hidden = true;

        renderDraftItems();

        const successMessage = isRevision
            ? 'Your revised request has been resubmitted.'
            : 'Your supply request has been submitted.';

        setNotice(
            requestNumber
                ? `${successMessage} Reference: ${requestNumber}`
                : successMessage
        );

        switchView('history-view');
        await loadMyRequests(1);
    } catch (error) {
        setError(error.message);
    } finally {
        state.saving = false;

        submitRequestButton.textContent = state.editingRequestId !== null
            ? 'Resubmit Request'
            : 'Submit Request';

        updateSubmitButton();
    }
});

cancelRevisionButton.addEventListener('click', () => {
    state.editingRequestId = null;
    state.draftItems = [];

    requestForm.reset();

    revisionNote.hidden = true;
    cancelRevisionButton.hidden = true;

    renderDraftItems();
    setNotice('Revision cancelled.');
    switchView('history-view');
});

/* ------------------------- Request history ------------------------ */

async function loadMyRequests(page = 1) {
    historyList.replaceChildren(
        element('p', 'empty-state', 'Loading request history...')
    );

    requestDetails.hidden = true;
    state.historyPage = page;

    try {
        const payload = await requestJson(
            `/api/requests/mine?page=${encodeURIComponent(page)}`
        );

        const requests = Array.isArray(payload?.data)
            ? payload.data
            : [];

        state.historyMeta = payload?.meta || {
            current_page: page,
            last_page: 1,
            per_page: 20,
            total: requests.length,
        };

        renderHistory(requests);
    } catch (error) {
        historyList.replaceChildren(
            element('p', 'empty-state', 'Could not load request history.')
        );

        setError(error.message);
    }
}

function renderHistory(requests) {
    historyList.replaceChildren();

    const meta = state.historyMeta || {
        current_page: 1,
        last_page: 1,
        total: requests.length,
    };

    if (requests.length === 0) {
        historyList.append(
            element('p', 'empty-state', 'You have not submitted any requests yet.')
        );
    }

    for (const request of requests) {
        const card = element('article', 'history-card');
        const header = element('div', 'history-card-header');
        const heading = element('div');

        heading.append(
            element('h4', '', request.request_number || 'Supply request'),
            element(
                'div',
                'history-meta',
                `Submitted ${formatDate(request.submitted_at)} · ${
                    request.items?.length || 0
                } item(s)`
            )
        );

        header.append(heading, statusBadge(request.status));

        card.append(header);

        card.append(
            element(
                'p',
                'history-purpose',
                request.purpose || 'No purpose recorded.'
            )
        );

        const detailsButton = element(
            'button',
            'button button-secondary button-small',
            'View Details'
        );

        detailsButton.type = 'button';

        detailsButton.addEventListener('click', () => {
            loadRequestDetails(request.id);
        });

        card.append(detailsButton);
        historyList.append(card);
    }

    historyPageLabel.textContent =
        `Page ${meta.current_page || 1} of ${meta.last_page || 1} · ${
            meta.total ?? requests.length
        } request(s)`;

    historyPrevious.disabled = (meta.current_page || 1) <= 1;
    historyNext.disabled =
        (meta.current_page || 1) >= (meta.last_page || 1);
}

historyPrevious.addEventListener('click', () => {
    if (state.historyPage > 1) {
        loadMyRequests(state.historyPage - 1);
    }
});

historyNext.addEventListener('click', () => {
    const meta = state.historyMeta;

    if (meta && state.historyPage < meta.last_page) {
        loadMyRequests(state.historyPage + 1);
    }
});

$('refresh-history').addEventListener('click', () => {
    loadMyRequests(state.historyPage);
});

/* ------------------------- Request details ------------------------ */

async function loadRequestDetails(requestId) {
    setError('');

    requestDetails.hidden = false;
    requestDetails.replaceChildren(
        element('p', 'empty-state', 'Loading request details...')
    );

    try {
        const payload = await requestJson(`/api/requests/${requestId}`);

        if (!payload?.data) {
            throw new ApiError(
                'The request details endpoint returned an unexpected response.'
            );
        }

        renderRequestDetails(payload.data);
        requestDetails.scrollIntoView({
            behavior: 'smooth',
            block: 'start',
        });
    } catch (error) {
        requestDetails.replaceChildren(
            element('p', 'empty-state', 'Could not load request details.')
        );

        setError(error.message);
    }
}

function renderRequestDetails(request) {
    requestDetails.replaceChildren();

    const headingRow = element('div', 'history-card-header');
    const heading = element('h3', '', request.request_number || 'Request details');

    headingRow.append(heading, statusBadge(request.status));
    requestDetails.append(headingRow);

    requestDetails.append(
        element('p', 'details-purpose', `Purpose: ${request.purpose || '—'}`),
        element(
            'p',
            'history-meta',
            `Submitted ${formatDate(request.submitted_at)}`
        )
    );

    const tableWrap = element('div', 'details-table-wrap');
    const table = element('table', 'details-table');
    const thead = element('thead');
    const headerRow = element('tr');

    for (const headingText of [
        'Supply',
        'Quantity requested',
        'Quantity issued',
        'Item remarks',
    ]) {
        headerRow.append(element('th', '', headingText));
    }

    thead.append(headerRow);
    table.append(thead);

    const tbody = element('tbody');

    for (const item of (request.items || [])) {
        const row = element('tr');

        row.append(
            element(
                'td',
                '',
                `${item.description || 'Supply'} (${item.stock_no || '—'})`
            ),
            element('td', '', item.quantity_requested ?? '—'),
            element(
                'td',
                '',
                item.quantity_issued === null || item.quantity_issued === undefined
                    ? '—'
                    : item.quantity_issued
            ),
            element('td', '', item.remarks || '—')
        );

        tbody.append(row);
    }

    table.append(tbody);
    tableWrap.append(table);
    requestDetails.append(tableWrap);

    requestDetails.append(
        element('h3', '', 'Status History')
    );

    const timeline = element('div', 'history-timeline');
    const history = Array.isArray(request.status_history)
        ? request.status_history
        : [];

    if (history.length === 0) {
        timeline.append(
            element('p', 'empty-state', 'No status-history events found.')
        );
    }

    for (const event of history) {
        const entry = element('div', 'timeline-entry');

        const transition = event.from_status
            ? `${formatStatus(event.from_status)} → ${formatStatus(event.to_status)}`
            : `Submitted · ${formatStatus(event.to_status)}`;

        entry.append(
            element('strong', '', transition),
            element(
                'p',
                '',
                event.remarks || 'No remarks recorded.'
            ),
            element(
                'p',
                '',
                `Changed by: ${event.changed_by?.name || '—'}`
            )
        );

        const time = element('time', '', formatDate(event.changed_at));

        entry.append(time);
        timeline.append(entry);
    }

    requestDetails.append(timeline);

    if (request.status === 'returned_for_revision') {
        const reviseButton = element(
            'button',
            'button button-primary',
            'Revise and Resubmit'
        );

        reviseButton.type = 'button';

        reviseButton.addEventListener('click', () => {
            startRevision(request);
        });

        requestDetails.append(reviseButton);
    }
}

function startRevision(request) {
    const unmatchedItems = [];

    const revisedItems = (request.items || [])
        .map((item) => {
            const catalogItem = state.catalog.find(
                (candidate) => candidate.stock_no === item.stock_no
            );

            if (!catalogItem) {
                unmatchedItems.push(item.description || item.stock_no);
                return null;
            }

            return {
                inventory_item_id: Number(catalogItem.id),
                quantity_requested: Number(item.quantity_requested),
                remarks: item.remarks || '',
                catalogItem,
            };
        })
        .filter(Boolean);

    state.editingRequestId = request.id;
    state.draftItems = revisedItems;

    requestPurpose.value = request.purpose || '';

    revisionNote.hidden = false;
    cancelRevisionButton.hidden = false;

    if (unmatchedItems.length > 0) {
        revisionNote.textContent =
            `Some original items are no longer in the active catalog: ${
                unmatchedItems.join(', ')
            }. Add suitable active items from the catalog if needed before resubmitting.`;
    } else {
        revisionNote.textContent =
            'Review the returned request, update its purpose or quantities, and resubmit it.';
    }

    renderDraftItems();
    setNotice(`Revision mode opened for ${request.request_number}.`);
    switchView('request-view');
}

$('refresh-history').addEventListener('click', () => {
    loadMyRequests(state.historyPage);
});

/* -------------------- Inventory Custodian workspace -------------------- */

const custodianState = {
    items: [],
    pending: [],
    activeView: 'inventory',
};

function switchCustodianView(view) {
    custodianState.activeView = view;
    document.querySelectorAll('[data-custodian-view]').forEach((button) => {
        const active = button.dataset.custodianView === view;
        button.classList.toggle('is-active', active);
        button.setAttribute('aria-current', active ? 'page' : 'false');
    });
    document.querySelectorAll('.custodian-view').forEach((section) => {
        section.hidden = section.id !== `custodian-${view}-view`;
    });
    setError('');
    if (view === 'inventory') loadInventory();
    if (view === 'requests') loadPendingRequests();
}

document.querySelectorAll('[data-custodian-view]').forEach((button) => {
    button.addEventListener('click', () => switchCustodianView(button.dataset.custodianView));
});

function asArray(payload) {
    if (Array.isArray(payload)) return payload;
    if (Array.isArray(payload?.data)) return payload.data;
    if (Array.isArray(payload?.data?.data)) return payload.data.data;
    return [];
}

function money(value) {
    const amount = Number(value);
    return Number.isFinite(amount)
        ? amount.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
        : (value ?? '—');
}

async function loadInventory() {
    const container = $('inventory-list');
    container.replaceChildren(element('p', 'empty-state', 'Loading inventory...'));
    try {
        const payload = await requestJson('/api/inventory-items?per_page=100');
        custodianState.items = asArray(payload);
        renderInventory();
    } catch (error) {
        container.replaceChildren(element('p', 'empty-state', 'Could not load inventory.'));
        setError(error.message);
    }
}

function renderInventory() {
    const container = $('inventory-list');
    container.replaceChildren();
    if (!custodianState.items.length) {
        container.append(element('p', 'empty-state', 'No inventory items yet. Add an item to begin.'));
        return;
    }

    const wrap = element('div', 'details-table-wrap');
    const table = element('table', 'details-table');
    const head = element('thead');
    const header = element('tr');
    ['Stock No.', 'Item', 'On hand', 'Unit', 'Avg. unit cost', 'Reorder level', 'Status', 'Actions'].forEach((label) => {
        header.append(element('th', '', label));
    });
    head.append(header);
    table.append(head);
    const body = element('tbody');

    for (const item of custodianState.items) {
        const row = element('tr');
        row.append(
            element('td', '', item.stock_no || '—'),
            element('td', '', item.name || '—'),
            element('td', '', money(item.quantity_on_hand)),
            element('td', '', item.unit_of_measure || '—'),
            element(
                'td',
                '',
                Number(item.average_unit_cost) > 0
                    ? `₱${money(item.average_unit_cost)}`
                    : '—'
            ),
            element('td', '', money(item.reorder_level))
        );
        const isActive =
            item.is_active === true ||
            item.is_active === 1 ||
            item.is_active === '1';

        row.append(element('td', '', isActive ? 'Active' : 'Inactive'));

        const actions = element('td');

        if (isActive) {
            const edit = element('button', 'button button-secondary button-small', 'Edit');
            edit.type = 'button';
            edit.addEventListener('click', () => openInventoryForm(item));

            const restock = element('button', 'button button-secondary button-small', 'Restock');
            restock.type = 'button';
            restock.addEventListener('click', () => openRestockForm(item));

            const dispose = element('button', 'button button-secondary button-small', 'Dispose');
            dispose.type = 'button';
            dispose.addEventListener('click', () => disposeItem(item));

            const deactivate = element('button', 'button button-secondary button-small', 'Deactivate');
            deactivate.type = 'button';
            deactivate.addEventListener('click', () => deactivateItem(item));

            actions.append(edit, restock, dispose, deactivate);
        } else {
            const activate = element(
                'button',
                'button button-secondary button-small',
                'Activate'
            );
            activate.type = 'button';
            activate.addEventListener('click', () => activateItem(item));
            actions.append(activate);
        }

        row.append(actions);
        body.append(row);
    }
    table.append(body);
    wrap.append(table);
    container.append(wrap);
}

function openInventoryForm(item = null) {
    const form = $('inventory-item-form');
    form.reset();
    $('inventory-item-id').value = item?.id ?? '';
    $('inventory-form-heading').textContent = item ? 'Edit item' : 'Add item';
    $('item-stock-no').value = item?.stock_no ?? '';
    $('item-name').value = item?.name ?? '';
    $('item-unit').value = item?.unit_of_measure ?? '';
    $('item-reorder-level').value = item?.reorder_level ?? '0';
    $('item-description').value = item?.description ?? '';
    form.hidden = false;
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

$('show-add-item').addEventListener('click', () => openInventoryForm());
$('cancel-inventory-item').addEventListener('click', () => {
    $('inventory-item-form').hidden = true;
});
$('refresh-inventory').addEventListener('click', loadInventory);

$('inventory-item-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const id = $('inventory-item-id').value;
    const body = {
        stock_no: $('item-stock-no').value.trim(),
        name: $('item-name').value.trim(),
        unit_of_measure: $('item-unit').value.trim(),
        reorder_level: Number($('item-reorder-level').value || 0),
        description: $('item-description').value.trim() || null,
    };
    const button = $('save-inventory-item');
    button.disabled = true;
    try {
        await requestJson(id ? `/api/inventory-items/${id}` : '/api/inventory-items', {
            method: id ? 'PATCH' : 'POST',
            body: JSON.stringify(body),
        });
        $('inventory-item-form').hidden = true;
        setNotice(id ? 'Inventory item updated.' : 'Inventory item added. Use Restock to record incoming stock.');
        await loadInventory();
    } catch (error) {
        setError(error.message);
    } finally {
        button.disabled = false;
    }
});

function openRestockForm(item) {
    const form = $('restock-form');

    form.reset();
    $('restock-item-id').value = item.id;
    $('restock-item-name').textContent =
        `${item.stock_no || ''} — ${item.name || ''}`;
    $('restock-quantity').value = '';
    $('restock-unit-cost').value = '0';
    $('restock-remarks').value = '';

    form.hidden = false;
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
    $('restock-quantity').focus();
}

$('cancel-restock').addEventListener('click', () => {
    $('restock-form').hidden = true;
    $('restock-form').reset();
});

$('restock-form').addEventListener('submit', async (event) => {
    event.preventDefault();

    const itemId = $('restock-item-id').value;
    const qty = Number($('restock-quantity').value);
    const unitCost = Number($('restock-unit-cost').value);
    const remarks = $('restock-remarks').value.trim();

    if (!itemId) {
        setError('Select an inventory item to restock.');
        return;
    }

    if (!Number.isFinite(qty) || qty <= 0) {
        setError('Enter a quantity greater than zero.');
        return;
    }

    if (!Number.isFinite(unitCost) || unitCost <= 0) {
        setError('Enter a valid unit cost.');
        return;
    }

    const button = $('save-restock');
    button.disabled = true;

    try {
        await requestJson(`/api/inventory-items/${itemId}/restocks`, {
            method: 'POST',
            body: JSON.stringify({
                quantity_received: qty,
                unit_cost: unitCost,
                remarks: remarks || null,
            }),
        });

        $('restock-form').hidden = true;
        $('restock-form').reset();
        setNotice('Stock restocked successfully.');
        await loadInventory();
    } catch (error) {
        setError(error.message);
    } finally {
        button.disabled = false;
    }
});

function disposeItem(item) {
    const form = $('dispose-form');

    form.reset();
    $('dispose-item-id').value = item.id;
    $('dispose-item-name').textContent =
        `${item.stock_no || ''} — ${item.name || ''}`;
    $('dispose-quantity').value = '';
    $('dispose-remarks').value = '';

    form.hidden = false;
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
    $('dispose-quantity').focus();
}

$('cancel-disposal').addEventListener('click', () => {
    $('dispose-form').hidden = true;
    $('dispose-form').reset();
});

$('dispose-form').addEventListener('submit', async (event) => {
    event.preventDefault();

    const itemId = $('dispose-item-id').value;
    const qty = Number($('dispose-quantity').value);
    const remarks = $('dispose-remarks').value.trim();

    if (!itemId) {
        setError('Select an inventory item to dispose.');
        return;
    }

    if (!Number.isFinite(qty) || qty <= 0) {
        setError('Enter a quantity greater than zero.');
        return;
    }

    if (!remarks) {
        setError('Enter the reason for disposal.');
        return;
    }

    const button = $('save-disposal');
    button.disabled = true;

    try {
        await requestJson(`/api/inventory-items/${itemId}/disposals`, {
            method: 'POST',
            body: JSON.stringify({
                quantity_disposed: qty,
                remarks: remarks,
            }),
        });

        $('dispose-form').hidden = true;
        $('dispose-form').reset();

        setNotice('Disposal recorded successfully.');
        await loadInventory();
    } catch (error) {
        setError(error.message);
    } finally {
        button.disabled = false;
    }
});

async function activateItem(item) {
    if (!window.confirm(`Reactivate ${item.name}? It will return to the active inventory.`)) return;

    try {
        await requestJson(`/api/inventory-items/${item.id}/activate`, {
            method: 'POST',
        });
        setNotice(`${item.name} activated.`);
        await loadInventory();
    } catch (error) {
        setError(error.message);
    }
}

async function deactivateItem(item) {
    if (!window.confirm(`Deactivate ${item.name}? It will no longer appear in the active catalog.`)) return;
    try {
        await requestJson(`/api/inventory-items/${item.id}`, { method: 'DELETE' });
        setNotice(`${item.name} deactivated.`);
        await loadInventory();
    } catch (error) {
        setError(error.message);
    }
}

async function loadPendingRequests() {
    const container = $('pending-requests');
    container.replaceChildren(element('p', 'empty-state', 'Loading requests...'));
    try {
        const payload = await requestJson('/api/requests/pending');
        custodianState.pending = asArray(payload);
        renderPendingRequests();
    } catch (error) {
        container.replaceChildren(element('p', 'empty-state', 'Could not load pending requests.'));
        setError(error.message);
    }
}

function renderPendingRequests() {
    const container = $('pending-requests');
    container.replaceChildren();
    if (!custodianState.pending.length) {
        container.append(element('p', 'empty-state', 'No pending requests.'));
        return;
    }
    for (const request of custodianState.pending) {
        const card = element('article', 'history-card');
        const header = element('div', 'history-card-header');
        const title = element('div');
        title.append(
            element('h4', '', request.request_number || `Request #${request.id}`),
            element('div', 'history-meta', `${request.requester?.name || request.user?.name || request.requester_name || 'Requester'} · ${formatDate(request.submitted_at || request.created_at)}`)
        );
        header.append(title, statusBadge(request.status || 'pending'));
        card.append(header);
        card.append(element('p', 'history-purpose', `Purpose: ${request.purpose || '—'}`));

        const wrap = element('div', 'details-table-wrap');
        const table = element('table', 'details-table');
        const head = element('thead');
        const hr = element('tr');
        ['Supply', 'Quantity'].forEach((text) => hr.append(element('th', '', text)));
        head.append(hr);
        table.append(head);
        const body = element('tbody');
        for (const item of (request.items || [])) {
            const row = element('tr');
            row.append(
                element('td', '', `${item.description || item.inventory_item?.name || item.name || 'Supply'} (${item.stock_no || item.inventory_item?.stock_no || '—'})`),
                element('td', '', item.quantity_requested ?? '—')
            );
            body.append(row);
        }
        table.append(body);
        wrap.append(table);
        card.append(wrap);

        const controls = element('div', 'form-actions');
        const release = element('button', 'button button-primary button-small', 'Release');
        release.type = 'button';
        release.addEventListener('click', () => decideRequest(request, 'release'));
        const returnButton = element('button', 'button button-secondary button-small', 'Return for revision');
        returnButton.type = 'button';
        returnButton.addEventListener('click', () => decideRequest(request, 'return_for_revision'));
        const reject = element('button', 'button button-secondary button-small', 'Reject');
        reject.type = 'button';
        reject.addEventListener('click', () => decideRequest(request, 'reject'));
        controls.append(release, returnButton, reject);
        card.append(controls);
        container.append(card);
    }
}

async function decideRequest(request, decision) {
    const labels = {
        release: 'release this request',
        reject: 'reject this request',
        return_for_revision: 'return this request for revision',
    };
    if (!window.confirm(`Are you sure you want to ${labels[decision]}?`)) return;
    let remarks = '';
    if (decision !== 'release') {
        remarks = window.prompt('Remarks (required):', '') ?? '';
        if (!remarks.trim()) {
            setError('Remarks are required for this decision.');
            return;
        }
    } else {
        remarks = window.prompt('Remarks (optional):', '') ?? '';
    }
    try {
        await requestJson(`/api/requests/${request.id}/decision`, {
            method: 'PATCH',
            body: JSON.stringify({ decision, remarks: remarks.trim() || null }),
        });
        setNotice(decision === 'release' ? 'Request released and stock updated.' : 'Request decision recorded.');
        await loadPendingRequests();
        await loadInventory();
    } catch (error) {
        setError(error.message);
    }
}

$('refresh-pending').addEventListener('click', loadPendingRequests);

function renderReportSection(container, title, payload) {
    const data = payload?.data ?? payload ?? {};

    if (title === 'Inventory activity') {
        container.append(element('h4', 'report-heading', title));

        const summary = data.summary ?? {};
        const monthly = summary.monthly_movements ?? {};
        const items = Array.isArray(data.items) ? data.items : [];

        const formatNumber = (value, decimals = 0) => {
            const number = Number(value ?? 0);

            return Number.isFinite(number)
                ? number.toLocaleString('en-PH', {
                    minimumFractionDigits: decimals,
                    maximumFractionDigits: decimals,
                })
                : '—';
        };

        const formatCurrency = (value) =>
            `₱${formatNumber(value, 2)}`;

        const totalQuantity = (type, field) =>
            items.reduce((total, item) => {
                const value = Number(
                    item.monthly_activity?.[type]?.[field] ?? 0
                );

                return total + (Number.isFinite(value) ? value : 0);
            }, 0);

        const summaryRows = [
            ['Inventory Items', formatNumber(summary.inventory_item_count)],
            ['Total Movements', formatNumber(summary.movement_count)],

            ['Restock Transactions',
                formatNumber(monthly.restocks?.movement_count)],
            ['Quantity Received',
                formatNumber(totalQuantity('restocks', 'quantity_received'), 2)],
            ['Total Restock Value',
                formatCurrency(monthly.restocks?.total_value)],

            ['Release Transactions',
                formatNumber(monthly.releases?.movement_count)],
            ['Quantity Released',
                formatNumber(totalQuantity('releases', 'quantity_released'), 2)],
            ['Total Release Value',
                formatCurrency(monthly.releases?.total_value)],

            ['Disposal Transactions',
                formatNumber(monthly.disposals?.movement_count)],
            ['Quantity Disposed',
                formatNumber(totalQuantity('disposals', 'quantity_disposed'), 2)],
            ['Total Disposal Value',
                formatCurrency(monthly.disposals?.total_value)],

            ['Current Inventory Value',
                formatCurrency(summary.current_inventory_value)],
        ];

        const summaryList = element('dl', 'report-summary');

        for (const [label, value] of summaryRows) {
            summaryList.append(
                element('dt', '', label),
                element('dd', '', value)
            );
        }

        container.append(summaryList);

        if (!items.length) {
            container.append(
                element('p', 'empty-state', 'No inventory items found.')
            );
            return;
        }

        const columns = [
            ['Stock No.', item => item.stock_no],
            ['Item', item => item.name],
            ['Status', item => item.is_active ? 'Active' : 'Inactive'],

            ['Restocks', item =>
                formatNumber(item.monthly_activity?.restocks?.movement_count)],
            ['Qty. Received', item =>
                formatNumber(item.monthly_activity?.restocks?.quantity_received, 2)],

            ['Releases', item =>
                formatNumber(item.monthly_activity?.releases?.movement_count)],
            ['Qty. Released', item =>
                formatNumber(item.monthly_activity?.releases?.quantity_released, 2)],

            ['Disposals', item =>
                formatNumber(item.monthly_activity?.disposals?.movement_count)],
            ['Qty. Disposed', item =>
                formatNumber(item.monthly_activity?.disposals?.quantity_disposed, 2)],

            ['Current Stock', item =>
                formatNumber(item.current_balance?.quantity_on_hand, 2)],
            ['Avg. Unit Cost', item =>
                formatCurrency(item.current_balance?.average_unit_cost)],
            ['Current Value', item =>
                formatCurrency(item.current_balance?.current_inventory_value)],
        ];

        const wrap = element('div', 'details-table-wrap');
        const table = element('table', 'details-table');
        const head = element('thead');
        const headerRow = element('tr');

        for (const [label] of columns) {
            headerRow.append(element('th', '', label));
        }

        head.append(headerRow);
        table.append(head);

        const body = element('tbody');

        for (const item of items) {
            const row = element('tr');

            for (const [, getValue] of columns) {
                row.append(
                    element('td', '', String(getValue(item) ?? '—'))
                );
            }

            body.append(row);
        }

        table.append(body);
        wrap.append(table);
        container.append(wrap);

        return;
    }

    // Preserve the existing generic renderer for other report sections.
    container.append(element('h4', 'report-heading', title));

    const summary = data.summary;

    if (summary && typeof summary === 'object' && !Array.isArray(summary)) {
        const list = element('dl', 'report-summary');

        for (const [key, value] of Object.entries(summary)) {
            list.append(
                element('dt', '', key.replaceAll('_', ' ')),
                element('dd', '', value ?? '—')
            );
        }

        container.append(list);
    }

    const rows = Array.isArray(data.items) ? data.items
        : Array.isArray(data.requests) ? data.requests
        : Array.isArray(data.data) ? data.data : [];

    if (rows.length) {
        const wrap = element('div', 'details-table-wrap');
        const table = element('table', 'details-table');
        const keys = [...new Set(rows.flatMap((row) => Object.keys(row)))].slice(0, 8);
        const head = element('thead');
        const headerRow = element('tr');

        keys.forEach((key) =>
            headerRow.append(element('th', '', key.replaceAll('_', ' ')))
        );

        head.append(headerRow);
        table.append(head);

        const body = element('tbody');

        rows.forEach((row) => {
            const tr = element('tr');

            keys.forEach((key) => {
                const value = row[key];

                tr.append(
                    element(
                        'td',
                        '',
                        value && typeof value === 'object'
                            ? JSON.stringify(value)
                            : value ?? '—'
                    )
                );
            });

            body.append(tr);
        });

        table.append(body);
        wrap.append(table);
        container.append(wrap);
    } else if (!summary) {
        container.append(
            element('p', 'empty-state', 'No report data returned for this month.')
        );
    }
}

async function loadReports() {
    const month = $('report-month').value;
    if (!month) {
        setError('Choose a month first.');
        return;
    }
    const container = $('report-results');
    container.replaceChildren(element('p', 'empty-state', 'Loading reports...'));
    try {
        const [inventoryReport, requestReport] = await Promise.all([
            requestJson(`/api/reports/monthly?month=${encodeURIComponent(month)}`),
            requestJson(`/api/reports/requests?month=${encodeURIComponent(month)}`),
        ]);
        container.replaceChildren();
        renderReportSection(container, 'Inventory activity', inventoryReport);
        renderReportSection(container, 'Supply requests', requestReport);
    } catch (error) {
        container.replaceChildren(element('p', 'empty-state', 'Could not load reports.'));
        setError(error.message);
    }
}

$('load-reports').addEventListener('click', loadReports);
$('report-month').value = new Date().toISOString().slice(0, 7);

/* ---------------------- Authentication events -------------------- */

loginForm.addEventListener('submit', async (event) => {
    event.preventDefault();

    setLoginError('');

    loginButton.disabled = true;
    loginButton.textContent = 'Signing in...';

    try {
        await refreshCsrfCookie();

        await requestJson('/login', {
            method: 'POST',
            body: JSON.stringify({
                email: $('email').value.trim(),
                password: $('password').value,
            }),
        });

        await loadCurrentUser();
        loginForm.reset();
    } catch (error) {
        showLogin(error.message || 'Sign-in failed. Please try again.');
        $('password').value = '';
    } finally {
        loginButton.disabled = false;
        loginButton.textContent = 'Sign in';
    }
});

logoutButton.addEventListener('click', async () => {
    logoutButton.disabled = true;
    logoutButton.textContent = 'Signing out...';

    setError('');

    try {
        await requestJson('/logout', {
            method: 'POST',
        });

        requestForm.reset();
        showLogin('You have been signed out successfully.');
    } catch (error) {
        if (error.status === 401) {
            showLogin('Your session has expired. Please sign in again.');
        } else {
            setError(error.message || 'Could not sign out. Please try again.');
        }
    } finally {
        logoutButton.disabled = false;
        logoutButton.textContent = 'Sign out';
    }
});

async function initializePage() {
    try {
        await loadCurrentUser();
    } catch (error) {
        if (error.status === 401) {
            showLogin();
        } else {
            showLogin(`Could not verify the current session. ${error.message}`);
        }
    }
}

initializePage();
