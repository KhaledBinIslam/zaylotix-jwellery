// The jewellery sidebar. One registry, used by the desktop sidebar, the mobile drawer and the bottom tab bar.
//
// RULE: an entry is shown ONLY when (a) its named route exists (Ziggy route().has) AND (b) the signed-in user
// holds its permission AND (c) its feature/package is granted. So a module's menu entry appears the moment its
// routes are registered, and a half-built module can never show a dead link or a "coming soon" placeholder.
//
// Route naming convention for modules: app.<module>.index  (e.g. app.rates.index, app.mortgages.index).
//
//   key      unique id
//   label    i18n key
//   route    Ziggy route name
//   icon     key of ICONS (support/navIcons.js)
//   perm     permission key (config/staff_permissions.php) — null = any signed-in user
//   feature  package/feature key the shop must have been granted — null = always on
//   owner    true = owner-only (never delegable)
//   active   Ziggy pattern that marks the entry current (defaults to the route's module prefix)
//   mobile   true = also shown in the phone bottom tab bar (max 4 are used)
export const NAV = [
    {
        group: 'overview', items: [
            { key: 'home', label: 'nav.home', route: 'app.home', icon: 'home', perm: null, active: 'app.home', mobile: true },
        ],
    },
    {
        group: 'rates', items: [
            { key: 'rates', label: 'nav.rates', route: 'app.rates.index', icon: 'coins', perm: 'rates.view', active: 'app.rates.*', mobile: true },
            { key: 'calculator', label: 'nav.calculator', route: 'app.calculator.index', icon: 'calc', perm: 'calculator.use', active: 'app.calculator.*', mobile: true },
            { key: 'converter', label: 'nav.converter', route: 'app.converter.index', icon: 'flask', perm: 'calculator.use', active: 'app.converter.*' },
        ],
    },
    {
        group: 'sales', items: [
            { key: 'pos', label: 'nav.pos', route: 'app.pos.index', icon: 'cart', perm: 'pos.sell', active: 'app.pos.*', mobile: true },
            { key: 'invoices', label: 'nav.invoices', route: 'app.invoices.index', icon: 'invoice', perm: 'sales.view', active: 'app.invoices.*' },
            { key: 'oldGold', label: 'nav.oldGold', route: 'app.oldGold.index', icon: 'scale', perm: 'oldgold.view', active: 'app.oldGold.*' },
            { key: 'orders', label: 'nav.orders', route: 'app.orders.index', icon: 'clipboard', perm: 'orders.view', feature: 'custom_orders', active: 'app.orders.*' },
        ],
    },
    {
        group: 'stock', items: [
            { key: 'items', label: 'nav.items', route: 'app.items.index', icon: 'gem', perm: 'inventory.view', active: 'app.items.*', mobile: true },
            { key: 'ornaments', label: 'nav.ornaments', route: 'app.ornaments.index', icon: 'gift', perm: 'inventory.view', feature: 'ornaments', active: 'app.ornaments.*' },
            { key: 'stockAudit', label: 'nav.stockAudit', route: 'app.stockAudits.index', icon: 'clipboard', perm: 'inventory.audit', active: 'app.stockAudits.*' },
            { key: 'transfers', label: 'nav.transfers', route: 'app.transfers.index', icon: 'truck', perm: 'inventory.transfer', active: 'app.transfers.*' },
        ],
    },
    {
        group: 'parties', items: [
            { key: 'customers', label: 'nav.customers', route: 'app.customers.index', icon: 'users', perm: 'customers.view', active: 'app.customers.*' },
            { key: 'ledger', label: 'nav.ledger', route: 'app.ledger.index', icon: 'book', perm: 'ledger.view', active: 'app.ledger.*' },
            { key: 'halkhata', label: 'nav.halkhata', route: 'app.halkhata.index', icon: 'chat', perm: 'ledger.collect', active: 'app.halkhata.*' },
            { key: 'suppliers', label: 'nav.suppliers', route: 'app.suppliers.index', icon: 'briefcase', perm: 'customers.view', active: 'app.suppliers.*' },
        ],
    },
    {
        group: 'mortgage', items: [
            { key: 'mortgages', label: 'nav.mortgages', route: 'app.mortgages.index', icon: 'lock', perm: 'mortgage.view', feature: 'mortgage', active: 'app.mortgages.*' },
        ],
    },
    {
        group: 'karigar', items: [
            { key: 'karigars', label: 'nav.karigars', route: 'app.karigars.index', icon: 'hammer', perm: 'karigar.view', feature: 'karigar', active: 'app.karigars.*' },
            { key: 'workOrders', label: 'nav.workOrders', route: 'app.workOrders.index', icon: 'factory', perm: 'karigar.view', feature: 'karigar', active: 'app.workOrders.*' },
        ],
    },
    {
        group: 'accounts', items: [
            { key: 'khata', label: 'nav.khata', route: 'app.khata.index', icon: 'receipt', perm: 'khata.view', active: 'app.khata.*' },
            { key: 'accounts', label: 'nav.accounts', route: 'app.accounts.index', icon: 'barChart', perm: 'accounts.view', active: 'app.accounts.*' },
        ],
    },
    {
        group: 'reports', items: [
            { key: 'reports', label: 'nav.reports', route: 'app.reports.index', icon: 'trending', perm: 'reports.view', active: 'app.reports.*' },
        ],
    },
    {
        group: 'admin', items: [
            { key: 'staff', label: 'nav.staff', route: 'app.staff.index', icon: 'shield', owner: true, active: 'app.staff.*' },
            { key: 'settings', label: 'nav.settings', route: 'app.settings.edit', icon: 'settings', perm: 'settings.manage', active: 'app.settings.*' },
            { key: 'activity', label: 'nav.activity', route: 'app.activity', icon: 'history', owner: true, active: 'app.activity' },
            { key: 'whatsapp', label: 'nav.whatsapp', route: 'app.whatsappCredential.index', icon: 'chat', owner: true, active: 'app.whatsappCredential.*' },
            { key: 'billing', label: 'nav.billing', route: 'app.subscriptionRenewal.index', icon: 'coins', owner: true, active: 'app.subscriptionRenewal.*' },
        ],
    },
];
