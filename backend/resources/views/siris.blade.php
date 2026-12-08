<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <meta
        name="description"
        content="SIRIS — Supply Inventory and Request Information System"
    >

    <title>SIRIS | Supply Inventory and Request Information System</title>

    <link rel="stylesheet" href="{{ asset('assets/siris.css') }}">
    <script src="{{ asset('assets/siris.js') }}" defer></script>
</head>
<body>
    <main class="auth-shell">

        <!-- Login screen -->
        <section class="auth-panel" id="login-panel">
            <div class="panel-heading">
                <h1 class="brand-title">SIRIS</h1>

                <p class="brand-subtitle">
                    Supply Inventory and Request Information System
                </p>
            </div>

            <div
                class="alert alert-error"
                id="login-error"
                role="alert"
                hidden
            ></div>

            <form id="login-form">
                <div class="form-group">
                    <label for="email">Email address</label>

                    <input
                        id="email"
                        name="email"
                        type="email"
                        autocomplete="username"
                        placeholder="Enter your email address"
                        required
                    >
                </div>

                <div class="form-group">
                    <label for="password">Password</label>

                    <input
                        id="password"
                        name="password"
                        type="password"
                        autocomplete="current-password"
                        placeholder="Enter your password"
                        required
                    >
                </div>

                <button
                    class="button button-primary button-full"
                    id="login-button"
                    type="submit"
                >
                    Sign in
                </button>
            </form>

            <p class="privacy-notice">We respect your privacy. For questions, please contact the office.</p>
        </section>

        <!-- Authenticated application -->
        <section
            class="auth-panel app-panel"
            id="dashboard-panel"
            hidden
        >
            <header class="app-header">
                <div class="app-brand">
                    <h1 class="app-brand-title">SIRIS</h1>

                    <p class="brand-subtitle">
                        Supply Inventory and Request Information System
                    </p>
                </div>

                <div class="account-summary">
                    <div class="account-copy">
                        <strong id="profile-name">—</strong>
                        <span id="profile-email">—</span>
                        <span class="role-badge" id="profile-role">—</span>
                    </div>

                    <button
                        class="button button-secondary button-small"
                        id="logout-button"
                        type="button"
                    >
                        Sign out
                    </button>
                </div>
            </header>

            <div
                class="alert alert-error"
                id="dashboard-error"
                role="alert"
                hidden
            ></div>

            <div
                class="alert alert-success"
                id="workspace-notice"
                role="status"
                hidden
            ></div>

            <!-- Requester tools -->
            <div id="requester-workspace" hidden>
                <div class="workspace-heading">
                    <h2>Requester Workspace</h2>

                    <p>
                        Browse supplies, submit requests, and monitor
                        their progress.
                    </p>
                </div>

                <nav class="workspace-nav" aria-label="Requester workspace">
                    <button
                        class="nav-button is-active"
                        type="button"
                        data-view="catalog-view"
                    >
                        Supply Catalog
                    </button>

                    <button
                        class="nav-button"
                        type="button"
                        data-view="request-view"
                    >
                        New Request
                        <span class="draft-count" id="draft-count">0</span>
                    </button>

                    <button
                        class="nav-button"
                        type="button"
                        data-view="history-view"
                    >
                        My Requests
                    </button>
                </nav>

                <!-- Supply catalog -->
                <section class="workspace-view" id="catalog-view">
                    <div class="section-heading">
                        <div>
                            <h3>Supply Catalog</h3>

                            <p>
                                Browse active supplies and their recorded
                                availability.
                            </p>
                        </div>

                        <button
                            class="button button-secondary button-small"
                            id="refresh-catalog"
                            type="button"
                        >
                            Refresh
                        </button>
                    </div>

                    <div class="catalog-grid" id="catalog-grid">
                        <p class="empty-state">Loading supply catalog...</p>
                    </div>

                    <p class="section-note">
                        Availability may change before release. The
                        Inventory Custodian verifies stock before issuing
                        supplies.
                    </p>
                </section>

                <!-- New request -->
                <section
                    class="workspace-view"
                    id="request-view"
                    hidden
                >
                    <div class="section-heading">
                        <div>
                            <h3>New Supply Request</h3>

                            <p>
                                Enter the purpose and quantities
                                of the supplies you need.
                            </p>
                        </div>
                    </div>

                    <div
                        class="revision-note"
                        id="revision-note"
                        hidden
                    >
                        You are revising a request returned by the
                        Inventory Custodian. Review the items and
                        resubmit when ready.
                    </div>

                    <form id="request-form">
                        <p class="privacy-notice">We respect your privacy. For questions, please contact the office.</p>

                        <div class="form-group">
                            <label for="request-purpose">
                                Purpose of request
                            </label>

                            <textarea
                                id="request-purpose"
                                name="purpose"
                                rows="3"
                                maxlength="2000"
                                placeholder="Explain the purpose of the request"
                                required
                            ></textarea>
                        </div>

                        <div class="section-heading selected-heading">
                            <div>
                                <h3>Selected Supplies</h3>

                                <p>
                                    Review the quantities before submitting.
                                </p>
                            </div>
                        </div>

                        <div id="selected-items">
                            <p class="empty-state">
                                No supplies selected yet. Open the
                                catalog to add items.
                            </p>
                        </div>

                        <div class="form-actions">
                            <button
                                class="button button-primary"
                                id="submit-request-button"
                                type="submit"
                                disabled
                            >
                                Submit Request
                            </button>

                            <button
                                class="button button-secondary"
                                id="cancel-revision-button"
                                type="button"
                                hidden
                            >
                                Cancel Revision
                            </button>
                        </div>
                    </form>
                </section>

                <!-- Request history -->
                <section
                    class="workspace-view"
                    id="history-view"
                    hidden
                >
                    <div class="section-heading">
                        <div>
                            <h3>My Requests</h3>

                            <p>
                                View your submitted requests and their
                                current status.
                            </p>
                        </div>

                        <button
                            class="button button-secondary button-small"
                            id="refresh-history"
                            type="button"
                        >
                            Refresh
                        </button>
                    </div>

                    <div id="history-list">
                        <p class="empty-state">Loading request history...</p>
                    </div>

                    <div class="pagination">
                        <button
                            class="button button-secondary button-small"
                            id="history-prev"
                            type="button"
                            disabled
                        >
                            Previous
                        </button>

                        <span id="history-page-label">Page 1</span>

                        <button
                            class="button button-secondary button-small"
                            id="history-next"
                            type="button"
                            disabled
                        >
                            Next
                        </button>
                    </div>

                    <!-- Request details -->
                    <section
                        class="details-panel"
                        id="request-details"
                        hidden
                    ></section>
                </section>
            </div>

            <!-- Inventory Custodian workspace -->
            <section id="custodian-workspace" hidden>
                <div class="workspace-heading">
                    <h2>Inventory Custodian</h2>
                </div>

                <nav class="workspace-nav" aria-label="Custodian workspace">
                    <button class="nav-button is-active" type="button" data-custodian-view="inventory">Inventory</button>
                    <button class="nav-button" type="button" data-custodian-view="requests">Requests</button>
                    <button class="nav-button" type="button" data-custodian-view="reports">Reports</button>
                </nav>

                <section class="workspace-view custodian-view" id="custodian-inventory-view">
                    <div class="section-heading">
                        <h3>Inventory</h3>
                        <div class="inline-actions">
                            <button class="button button-secondary button-small" id="refresh-inventory" type="button">Refresh</button>
                            <button class="button button-primary button-small" id="show-add-item" type="button">Add item</button>
                        </div>
                    </div>

                    <form id="inventory-item-form" class="compact-form" hidden>
                        <h4 id="inventory-form-heading">Add item</h4>
                        <input type="hidden" id="inventory-item-id">
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="item-stock-no">Stock No.</label>
                                <input id="item-stock-no" maxlength="50" required>
                            </div>
                            <div class="form-group">
                                <label for="item-name">Name</label>
                                <input id="item-name" maxlength="150" required>
                            </div>
                            <div class="form-group">
                                <label for="item-unit">Unit</label>
                                <input id="item-unit" maxlength="50" required>
                            </div>
                            <div class="form-group">
                                <label for="item-reorder-level">Reorder level</label>
                                <input id="item-reorder-level" type="number" min="0" step="0.01" value="0">
                            </div>
                            <div class="form-group form-grid-wide">
                                <label for="item-description">Description (optional)</label>
                                <textarea id="item-description" rows="2" maxlength="2000"></textarea>
                            </div>
                        </div>
                        <div class="form-actions">
                            <button class="button button-primary" id="save-inventory-item" type="submit">Save item</button>
                            <button class="button button-secondary" id="cancel-inventory-item" type="button">Cancel</button>
                        </div>
                    </form>
		<form id="restock-form" class="compact-form" hidden>
    <h4>Restock item</h4>

    <input type="hidden" id="restock-item-id">

    <div class="form-group">
        <label>Item</label>
        <p id="restock-item-name"></p>
    </div>

    <div class="form-grid">
        <div class="form-group">
            <label for="restock-quantity">Quantity received</label>
            <input
                id="restock-quantity"
                type="number"
                min="0.01"
                step="any"
                required
            >
        </div>

        <div class="form-group">
            <label for="restock-unit-cost">Unit cost (₱)</label>
            <input
                id="restock-unit-cost"
                type="number"
                min="0.0001"
                step="0.0001"
                required
            >
        </div>

        <div class="form-group form-grid-wide">
            <label for="restock-remarks">Remarks (optional)</label>
            <textarea
                id="restock-remarks"
                rows="2"
                maxlength="2000"
            ></textarea>
        </div>
    </div>

    <div class="form-actions">
        <button
            class="button button-primary"
            id="save-restock"
            type="submit"
        >
            Record restock
        </button>

        <button
            class="button button-secondary"
            id="cancel-restock"
            type="button"
        >
            Cancel
        </button>
    </div>
</form>
                    <form id="dispose-form" class="compact-form" hidden>
                        <h4>Dispose inventory</h4>
                        <input type="hidden" id="dispose-item-id">

                        <div class="form-group">
                            <label for="dispose-item-name">Item</label>
                            <p id="dispose-item-name"></p>
                        </div>

                        <div class="form-grid">
                            <div class="form-group">
                                <label for="dispose-quantity">Quantity to dispose</label>
                                <input
                                    id="dispose-quantity"
                                    type="number"
                                    min="0.01"
                                    step="any"
                                    required
                                >
                            </div>

                            <div class="form-group form-grid-wide">
                                <label for="dispose-remarks">Reason for disposal</label>
                                <textarea
                                    id="dispose-remarks"
                                    rows="2"
                                    maxlength="2000"
                                    required
                                ></textarea>
                            </div>
                        </div>

                        <div class="form-actions">
                            <button
                                class="button button-primary"
                                id="save-disposal"
                                type="submit"
                            >Record disposal</button>

                            <button
                                class="button button-secondary"
                                id="cancel-disposal"
                                type="button"
                            >Cancel</button>
                        </div>
                    </form>

                    <div id="inventory-list"><p class="empty-state">Loading inventory...</p></div>
                </section>

                <section class="workspace-view custodian-view" id="custodian-requests-view" hidden>
                    <div class="section-heading">
                        <h3>Pending requests</h3>
                        <button class="button button-secondary button-small" id="refresh-pending" type="button">Refresh</button>
                    </div>
                    <div id="pending-requests"><p class="empty-state">Loading requests...</p></div>
                </section>

                <section class="workspace-view custodian-view" id="custodian-reports-view" hidden>
                    <div class="section-heading">
                        <h3>Reports</h3>
                        <div class="inline-actions">
                            <input id="report-month" type="month" aria-label="Report month">
                            <button class="button button-primary button-small" id="load-reports" type="button">View</button>
                        </div>
                    </div>
                    <div id="report-results"><p class="empty-state">Choose a month and view reports.</p></div>
                </section>
            </section>

            <!-- System Administrator workspace -->
            <section id="restricted-workspace" hidden>
                <div class="workspace-heading">
                    <h2 id="restricted-heading">User management</h2>
                    <p>Manage SIRIS accounts and access.</p>
                </div>

                <section class="workspace-view">
                    <div class="section-heading">
                        <h3>User accounts</h3>
                        <button class="button button-secondary button-small"
                                id="admin-refresh-users" type="button">Refresh</button>
                    </div>

                    <div class="form-grid">
                        <div class="form-group">
                            <label for="admin-user-search">Search</label>
                            <input id="admin-user-search" type="search"
                                   maxlength="100" placeholder="Name or email">
                        </div>
                        <div class="form-group">
                            <label for="admin-role-filter">Role</label>
                            <select id="admin-role-filter">
                                <option value="">All roles</option>
                                <option value="requester">Requester</option>
                                <option value="inventory_custodian">Inventory Custodian</option>
                                <option value="system_admin">System Administrator</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="admin-status-filter">Status</label>
                            <select id="admin-status-filter">
                                <option value="">All accounts</option>
                                <option value="1">Active</option>
                                <option value="0">Inactive</option>
                            </select>
                        </div>
                    </div>

                    <div id="admin-user-list" aria-live="polite">
                        <p class="empty-state">Loading accounts...</p>
                    </div>

                    <div class="pagination" id="admin-user-pagination">
                        <button class="button button-secondary button-small"
                                id="admin-users-previous" type="button">Previous</button>
                        <span id="admin-users-page-label">Page 1</span>
                        <button class="button button-secondary button-small"
                                id="admin-users-next" type="button">Next</button>
                    </div>
                </section>

                <section class="workspace-view">
                    <h3 id="admin-form-heading">Create account</h3>
                    <form id="admin-user-form" class="compact-form">
                        <p class="privacy-notice">We respect your privacy. For questions, please contact the office.</p>

                        <input id="admin-edit-user-id" type="hidden">
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="admin-user-name">Full name</label>
                                <input id="admin-user-name" maxlength="255" required>
                            </div>
                            <div class="form-group">
                                <label for="admin-user-email">Email</label>
                                <input id="admin-user-email" type="email"
                                       maxlength="255" required>
                            </div>
                            <div class="form-group">
                                <label for="admin-user-role">Role</label>
                                <select id="admin-user-role" required>
                                    <option value="requester">Requester</option>
                                    <option value="inventory_custodian">Inventory Custodian</option>
                                    <option value="system_admin">System Administrator</option>
                                </select>
                            </div>
                            <div class="form-group" id="admin-password-group">
                                <label for="admin-user-password">Password (minimum 12 characters)</label>
                                <input id="admin-user-password" type="password"
                                       minlength="12" autocomplete="new-password">
                            </div>
                            <div class="form-group" id="admin-confirm-password-group">
                                <label for="admin-user-password-confirmation">Confirm password</label>
                                <input id="admin-user-password-confirmation"
                                       type="password" minlength="12"
                                       autocomplete="new-password">
                            </div>
                        </div>
                        <div class="form-actions">
                            <button class="button button-primary" id="admin-user-save"
                                    type="submit">Create account</button>
                            <button class="button button-secondary" id="admin-user-cancel"
                                    type="button" hidden>Cancel edit</button>
                        </div>
                    </form>
                </section>
            </section>
        </section>
    </main>
</body>
</html>
