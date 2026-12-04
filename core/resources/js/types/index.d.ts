/** Props shared with every Inertia page by App\Http\Middleware\HandleInertiaRequests. */

export interface BrandingProps {
    name: string;
    logo: string;
    logo_light: string;
    logo_width: number;
    logo_height: number;
}

/** Developer credit — shared only for an authenticated session, rendered only by the footer. */
export interface CreditProps {
    text: string;
    url: string | null;
}

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    initials: string;
    roles: Array<{ value: string; label: string }>;
}

export interface NavItem {
    key: string;
    label: string;
    icon: string;
    route: string | null;
    href: string | null;
    ability: string;
    /**
     * The item is PARKED: it renders disabled with a "later" badge and links nowhere.
     *
     * Either the screen does not exist yet, or it exists and the team is not meant to use it. The
     * sidebar draws both the same way on purpose — "not for you today" is the whole message, and
     * an operator has no use for the difference.
     */
    later: boolean;
    /** A count worth the operator's eye, or null. Zero is never sent. */
    badge: number | null;
    active: boolean;
}

export interface NavGroup {
    key: string;
    label: string;
    items: NavItem[];
}

/**
 * Ability map for hiding affordances. NOT authorisation — every route is checked on the server
 * (see EnsureDashboardAccess + the `can:` middleware, proven by RouteAuthorizationTest).
 */
export type Abilities = Record<string, boolean>;

export interface SharedProps {
    app: { name: string };
    locale: 'ar' | 'en';
    dir: 'rtl' | 'ltr';
    branding: BrandingProps;
    credit: CreditProps | null;
    auth: { user: AuthUser | null };
    abilities: Abilities;
    nav: NavGroup[];
    /** The active locale's dictionary. Empty until the i18n backlog's step 1 — `t()` falls back. */
    translations: Translations;
    flash: { status: string | null; error: string | null; warning: string | null };
    /** the modes that are ON (Testing, Emergency, Lock): the banner of every dashboard page */
    modes: Array<{ name: string; reason: string; by: string; at: string }>;
    errors: Record<string, string>;
    [key: string]: unknown;
}

export type PageProps<T extends Record<string, unknown> = Record<string, unknown>> = SharedProps & T;

/** One crumb in the shell's breadcrumb trail; the last one is rendered as the current page. */
export interface Crumb {
    label: string;
    href?: string;
}

// ── the server-side table contract (App\Support\Table\TableQuery) ────────────────────────────

/**
 * The flat `key => string` dictionary for the active locale (i18n step 0).
 *
 * Empty today: `t()` from `@/lib/i18n` falls back to the literal it is given, so the seam exists
 * without anything having been translated yet.
 */
export type Translations = Record<string, string>;

export interface TableMeta {
    page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number | null;
    to: number | null;
    sort: string | null;
    direction: 'asc' | 'desc';
    search: string | null;
    filters: Record<string, string | null>;
    sortable: string[];
    filterable: string[];
    /**
     * Declared filters that are not columns — the server applies them itself
     * (App\Support\Table\TableQuery::virtual). The table treats them exactly like the others;
     * the distinction only matters on the server.
     */
    virtual: string[];
    /**
     * Did the SERVER offer a CSV of this view? The button is rendered from this and nothing else:
     * a screen whose controller declared no export columns has no export, and the client never
     * decides what may leave the database.
     */
    exportable: boolean;
}

export interface TablePayload<Row> {
    data: Row[];
    meta: TableMeta;
}

/**
 * Whether a CREATE control may be offered before the write-switch, and the sentence to show
 * instead (App\Domain\Catalog\PreSwitch).
 *
 * A created row is DELETED by the next rebuild — the catalogue tables are rebuilt from the legacy
 * app on every rehearsal and on switch night — so creating is refused until the switch, while
 * editing, browsing and training stay open. The server refuses again on the write path; this is
 * what stops the team discovering it by clicking.
 */
export interface PreSwitchState {
    write_switch_completed: boolean;
    /** The control is refused. `message` says why; `caveat` is null. */
    blocked: boolean;
    message: string | null;
    /**
     * The control WORKS, and still costs something (item 5, 2026-09-18).
     *
     * Exactly one of `message` and `caveat` is ever set, and both are null once the switch has
     * happened — then there is nothing left to say and the sentence disappears rather than
     * becoming furniture nobody reads.
     */
    caveat: string | null;
    label: string;
}
