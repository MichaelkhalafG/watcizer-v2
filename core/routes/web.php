<?php

use App\Domain\Access\Role;
use App\Http\Controllers\Compat\SitemapCompatController;
use App\Http\Controllers\Compat\StockAlertController;
use App\Http\Controllers\Compat\UnsubscribeController;
use App\Http\Controllers\Feeds\GoogleFeedController;
use App\Http\Controllers\Feeds\MetaFeedController;
use App\Http\Controllers\Manage\ActivityController;
use App\Http\Controllers\Manage\AdCatalogController;
use App\Http\Controllers\Manage\AddonController;
use App\Http\Controllers\Manage\Auth\LoginController;
use App\Http\Controllers\Manage\BannerController;
use App\Http\Controllers\Manage\BrandVisibilityController;
use App\Http\Controllers\Manage\BlogController;
use App\Http\Controllers\Manage\CampaignController;
use App\Http\Controllers\Manage\CategoryController;
use App\Http\Controllers\Manage\CustomerController;
use App\Http\Controllers\Manage\GiftGuideController;
use App\Http\Controllers\Manage\GiftOfferController;
use App\Http\Controllers\Manage\HomeController;
use App\Http\Controllers\Manage\HomeRailController;
use App\Http\Controllers\Manage\InventoryController;
use App\Http\Controllers\Manage\LookupController;
use App\Http\Controllers\Manage\MediaController;
use App\Http\Controllers\Manage\MediaPruneController;
use App\Http\Controllers\Manage\OrderController;
use App\Http\Controllers\Manage\PaymentBadgeController;
use App\Http\Controllers\Manage\PaymentSettingsController;
use App\Http\Controllers\Manage\PlacementController;
use App\Http\Controllers\Manage\ProductController;
use App\Http\Controllers\Manage\ProductGroupController;
use App\Http\Controllers\Manage\ProductPickerController;
use App\Http\Controllers\Manage\ProfileController;
use App\Http\Controllers\Manage\PromotionController;
use App\Http\Controllers\Manage\MailCampaignController;
use App\Http\Controllers\Manage\ReEngagementController;
use App\Http\Controllers\Manage\NotFoundController;
use App\Http\Controllers\Manage\ReviewController;
use App\Http\Controllers\Manage\ModeController;
use App\Http\Controllers\Manage\SeasonController;
use App\Http\Controllers\Manage\SeoTextController;
use App\Http\Controllers\Manage\ShippingController;
use App\Http\Controllers\Manage\StorefrontController;
use App\Http\Controllers\Manage\UnitController;
use App\Http\Controllers\Manage\UserRoleController;
use App\Http\Controllers\Manage\PickupChecksController;
use App\Http\Controllers\Manage\PickupController;
use App\Http\Controllers\Manage\WheelController;
use App\Http\Middleware\EnsureDashboardAccess;
use App\Http\Middleware\EnsureStorefrontScope;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ManageHeaders;
use App\Http\Middleware\SetDashboardLocale;
use App\Http\Controllers\EleganceController;
use App\Http\Middleware\EleganceHeaders;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
|--------------------------------------------------------------------------
| The dashboard (CLEAN_CORE_STUDY §1: Inertia dashboard at /manage on the core host)
|--------------------------------------------------------------------------
|
| Authorisation is layered, and both layers are on the SERVER:
|
|   1. `auth` + EnsureDashboardAccess — signed in AND holding a core role. A customer with a valid
|      storefront account gets 403 here, because `users.type` grants nothing (AGENTS §2.18).
|   2. `can:<ability>` per route group — what this role may actually do.
|
| The sidebar hides what a role cannot reach, but hiding is never the control: every route below
| is proven to refuse by `tests/Feature/Manage/RouteAuthorizationTest.php`, which drives a
| data-entry session straight at the admin URLs.
|
| Wave 4B/4C/4D screens are deliberately NOT stubbed as routes. They appear in the sidebar as
| disabled items carrying their wave, so nothing links to a half-built page.
|
*/

Route::prefix('manage')->name('manage.')->middleware(ManageHeaders::class)->group(function (): void {
    // Sign-in is open (guests must reach it) but rate-limited in the controller.
    Route::get('login', [LoginController::class, 'show'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->middleware('throttle:20,1')->name('login.store');
    Route::post('logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

    Route::middleware(['auth', EnsureDashboardAccess::class])->group(function (): void {
        Route::get('/', HomeController::class)->middleware('can:'.Role::VIEW_DASHBOARD)->name('home');

        /*
        | PROFILE -- the signed-in operator's own, and no ability beyond reaching the
        | dashboard: the route takes no id, so there is no other person's profile to
        | authorise. Name, e-mail and password are READ-ONLY here because `users` is a
        | legacy table core may not write (AGENTS 3); the save touches
        | `core_user_preferences` and nothing else.
        */
        Route::get('profile', [ProfileController::class, 'show'])->name('profile');
        Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
        /*
        | The operator's OWN password (AGENTS §2.18, 2026-09-20). No id in the path and
        | none accepted: this changes the requesting account and there is no other one to
        | reach. Throttled because it takes a current password, which makes it a place to
        | guess one.
        */
        Route::put('profile/password', [ProfileController::class, 'password'])
            ->middleware('throttle:10,1')->name('profile.password');

        // Uploads: data-entry needs them for 4B's product forms, so the ability is theirs too.
        Route::post('media', [MediaController::class, 'store'])->middleware('can:'.Role::MANAGE_MEDIA)->name('media.store');

        /*
        | THE STOREFRONTS PAGE: DEVELOPER ONLY since 2026-11-29 (Role::DEVELOPER_ONLY). The list and the settings form
        | are the shop's wiring (the row, the domain, the identity, the mailbox). An administrator is answered 403 here
        | and keeps what the team changes: the free-shipping threshold (the Shipping prices page), pick up in store,
        | the weekly e-mail and the e-mail campaigns (below, still on manage-storefronts).
        */
        Route::middleware('can:'.Role::MANAGE_STOREFRONT_SETUP)->group(function (): void {
            Route::get('storefronts', [StorefrontController::class, 'index'])->name('storefronts.index');
            /*
             * SCOPED (security audit, Finding 1, 2026-09-23). These two carried `can:` alone, which
             * asks the unscoped question — so a Brand-Fashion-scoped admin could rename or disable
             * the live Watchizer storefront by editing `/manage/storefronts/1`. The audit's step 4
             * reached it through the escalation; with the escalation closed it was still reachable
             * directly.
             */
            Route::middleware(EnsureStorefrontScope::with(Role::MANAGE_STOREFRONT_SETUP))->group(function (): void {
                Route::get('storefronts/{storefront}/edit', [StorefrontController::class, 'edit'])->name('storefronts.edit');
                Route::put('storefronts/{storefront}', [StorefrontController::class, 'update'])->name('storefronts.update');
            });
        });

        /*
        | THE SEASONS PAGE (2026-11-29): DEVELOPER ONLY (manage-seasons). Each shop's season and the dates that switch
        | it on and off; the shops read what is on now from the cache-stamp answer.
        */
        /*
        | THE MODES PAGE (2026-12-04): DEVELOPER ONLY (manage-modes). Testing, Emergency and Lock Mode: on or off, with
        | a reason. The same switch as `php artisan mode:on|off` (App\Domain\Modes\Modes).
        */
        Route::middleware('can:'.Role::MANAGE_MODES)->group(function (): void {
            Route::get('modes', [ModeController::class, 'index'])->name('modes.index');
            Route::put('modes/{mode}', [ModeController::class, 'update'])->where('mode', '[a-z]+')->name('modes.update');
        });

        Route::middleware('can:'.Role::MANAGE_SEASONS)->group(function (): void {
            Route::get('seasons', [SeasonController::class, 'index'])->name('seasons.index');
            Route::put('seasons/{storefront}', [SeasonController::class, 'update'])
                ->middleware(EnsureStorefrontScope::with(Role::MANAGE_SEASONS))->name('seasons.update');
        });

        // A shop's weekly e-mail and its e-mail campaigns: an administrator's, as before (manage-storefronts), scoped.
        Route::middleware('can:'.Role::MANAGE_STOREFRONTS)->group(function (): void {
            Route::middleware(EnsureStorefrontScope::with(Role::MANAGE_STOREFRONTS))->group(function (): void {
                // The weekly re-engagement e-mail: pause switch, audience, team addresses (2026-10-01).
                Route::get('storefronts/{storefront}/reengagement', [ReEngagementController::class, 'index'])->name('reengagement.index');
                Route::put('storefronts/{storefront}/reengagement', [ReEngagementController::class, 'update'])->name('reengagement.update');
                // Pause/resume alone, and re-planning this week from the saved settings (rework, 2026-10-01).
                Route::post('storefronts/{storefront}/reengagement/pause', [ReEngagementController::class, 'pause'])->name('reengagement.pause');
                Route::post('storefronts/{storefront}/reengagement/replan', [ReEngagementController::class, 'replan'])->name('reengagement.replan');
                // The products the team may pick for the next e-mail (R4) — the shared picker search.
                Route::get('storefronts/{storefront}/reengagement/products', [ProductPickerController::class, 'search'])->name('reengagement.products');
                // The e-mail campaigns and the abandoned-cart e-mail (2026-11-24, plan items 1 and 5): admin only, scoped.
                Route::get('storefronts/{storefront}/mail-campaigns', [MailCampaignController::class, 'index'])->name('mailcampaigns.index');
                Route::put('storefronts/{storefront}/mail-campaigns/reminder', [MailCampaignController::class, 'reminder'])->name('mailcampaigns.reminder');
                Route::post('storefronts/{storefront}/mail-campaigns/reminder/test', [MailCampaignController::class, 'reminderTest'])->name('mailcampaigns.reminder.test');
                Route::post('storefronts/{storefront}/mail-campaigns/count', [MailCampaignController::class, 'count'])->name('mailcampaigns.count');
                Route::get('storefronts/{storefront}/mail-campaigns/template', [MailCampaignController::class, 'template'])->name('mailcampaigns.template');
                Route::post('storefronts/{storefront}/mail-campaigns/upload', [MailCampaignController::class, 'upload'])->name('mailcampaigns.upload');
                Route::get('storefronts/{storefront}/mail-campaigns/products', [ProductPickerController::class, 'search'])->name('mailcampaigns.products');
                Route::post('storefronts/{storefront}/mail-campaigns', [MailCampaignController::class, 'store'])->name('mailcampaigns.store');
                Route::put('storefronts/{storefront}/mail-campaigns/{campaign}', [MailCampaignController::class, 'update'])->whereNumber('campaign')->name('mailcampaigns.update');
                Route::get('storefronts/{storefront}/mail-campaigns/{campaign}/preview', [MailCampaignController::class, 'preview'])->whereNumber('campaign')->name('mailcampaigns.preview');
                Route::post('storefronts/{storefront}/mail-campaigns/{campaign}/test', [MailCampaignController::class, 'test'])->whereNumber('campaign')->name('mailcampaigns.test');
                Route::post('storefronts/{storefront}/mail-campaigns/{campaign}/send', [MailCampaignController::class, 'send'])->whereNumber('campaign')->name('mailcampaigns.send');
                Route::post('storefronts/{storefront}/mail-campaigns/{campaign}/cancel', [MailCampaignController::class, 'cancel'])->whereNumber('campaign')->name('mailcampaigns.cancel');
            });
        });

        /*
        |--------------------------------------------------------------------------
        | Wave 4B — the catalogue the team lives in
        |--------------------------------------------------------------------------
        |
        | Three groups, three abilities, and one extra middleware wherever the URL
        | names a storefront.
        |
        | `EnsureStorefrontScope` is the rule wave 4A's review left for 4B
        | (study §3.11.14): `can:manage-catalog` answers the UNSCOPED question, so a
        | grant limited to storefront 1 passes it even when the URL says storefront 2.
        | The scope middleware asks again with the storefront in hand and answers
        | **404**, never 403 — a 403 confirms the row exists and turns the URL into an
        | id oracle. `RouteAuthorizationTest` asserts that every `{storefront}` route
        | below carries it.
        |
        | Products are SHARED across storefronts (D3), so the product screens take the
        | storefront as a path segment that selects WHICH placement columns are shown
        | rather than which products exist — and they still carry the scope check,
        | because they can write that storefront's placement row.
        |
        */
        Route::middleware([
            'can:'.Role::MANAGE_CATALOG,
            EnsureStorefrontScope::with(Role::MANAGE_CATALOG),
        ])->group(function (): void {
            Route::get('storefronts/{storefront}/products', [ProductController::class, 'index'])->name('products.index');
            Route::get('storefronts/{storefront}/products/create', [ProductController::class, 'create'])->name('products.create');
            Route::post('storefronts/{storefront}/products', [ProductController::class, 'store'])->name('products.store');
            Route::get('storefronts/{storefront}/products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
            Route::put('storefronts/{storefront}/products/{product}', [ProductController::class, 'update'])->name('products.update');
            Route::post('storefronts/{storefront}/products/bulk', [ProductController::class, 'bulk'])->name('products.bulk');
            // M1v (2026-10-30): the bulk PRICE change — preview (writes nothing), apply (after a confirm), undo one batch
            Route::post('storefronts/{storefront}/products/bulk-price/preview', [ProductController::class, 'bulkPricePreview'])->name('products.bulk_price.preview');
            Route::post('storefronts/{storefront}/products/bulk-price', [ProductController::class, 'bulkPriceApply'])->name('products.bulk_price');
            Route::post('storefronts/{storefront}/products/bulk-price/{batch}/undo', [ProductController::class, 'bulkPriceUndo'])
                ->whereNumber('batch')->name('products.bulk_price.undo');
            /*
            | Archive ONE product, from the form that created it (W-6, 2026-09-19).
            |
            | There was no DELETE route for a product at all: archiving existed only as a bulk
            | action on the list, so a junior who had just created a duplicate had to leave the
            | form, find the row again among 7,713, tick it and use the bulk bar.
            |
            | `DELETE` and not `POST`, because the verb is the truth: it soft-deletes. Same
            | ability, same storefront scope and the same writer the bulk action calls -- the
            | route is new, the rule is not.
            */
            /*
            | 12 Dec 2026 (Michael): DELETE IS AN ADMINISTRATOR'S. The single delete, the trash, a restore from it and a
            | permanent delete answer 403 to every other role (Role::DELETE_PRODUCTS); the bulk delete/restore checks the
            | same ability in the action itself. `trash` before `{product}` so the word is never read as an id.
            */
            Route::middleware('can:'.Role::DELETE_PRODUCTS)->group(function (): void {
                Route::get('storefronts/{storefront}/products/trash', [ProductController::class, 'trash'])->name('products.trash');
                Route::delete('storefronts/{storefront}/products/{product}', [ProductController::class, 'destroy'])->whereNumber('product')->name('products.destroy');
                Route::post('storefronts/{storefront}/products/{product}/restore', [ProductController::class, 'restoreOne'])->whereNumber('product')->name('products.restore');
                Route::delete('storefronts/{storefront}/products/{product}/purge', [ProductController::class, 'purge'])->whereNumber('product')->name('products.purge');
            });

            /*
            | The category tree, per storefront -- and SPLIT BY BLAST RADIUS (item 6, 2026-09-18).
            |
            | Reading it and RENAMING a node stay on manage-catalog, which data-entry holds: that
            | is their daily work and a rename changes a word on a page.
            |
            | Creating, moving, reordering and deactivating change the tree's SHAPE, and on 7,713
            | products that moves every item underneath, the breadcrumb, the menu and the derived
            | family. A mis-drag is one gesture and a day's work to unpick, so those four are
            | admin-only through edit-category-tree. The SCREEN says so rather than hiding the
            | controls -- an operator who cannot click needs to know it is a rule, not a fault.
            */
            Route::get('storefronts/{storefront}/categories', [CategoryController::class, 'index'])->name('categories.index');
            Route::put('storefronts/{storefront}/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
            // The category's picture: its own, the automatic one, or none (Part 5, 2026-11-05). On the rename
            // ability: it changes what the menu draws, not the shape of the tree.
            Route::put('storefronts/{storefront}/categories/{category}/image', [CategoryController::class, 'image'])
                ->where('category', '[0-9]+')->name('categories.image');

            Route::middleware('can:'.Role::EDIT_CATEGORY_TREE)->group(function (): void {
                Route::post('storefronts/{storefront}/categories', [CategoryController::class, 'store'])->name('categories.store');
                Route::put('storefronts/{storefront}/categories/{category}/move', [CategoryController::class, 'move'])->name('categories.move');
                Route::post('storefronts/{storefront}/categories/reorder', [CategoryController::class, 'reorder'])->name('categories.reorder');
                Route::delete('storefronts/{storefront}/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');
            });
        });

        /*
        | VARIANTS (2 Jan 2027): every colour or size is a normal product, and a group links them. Groups are shared by the
        | shops, as products are; the controller shows and saves the shop part only for the shops an account works on.
        */
        Route::middleware('can:'.Role::MANAGE_CATALOG)->group(function (): void {
            Route::get('variants', [ProductGroupController::class, 'index'])->name('variants.index');
            Route::get('variants/create', [ProductGroupController::class, 'create'])->name('variants.create');
            Route::get('variants/products', [ProductGroupController::class, 'productSearch'])->name('variants.products');
            Route::get('variants/name', [ProductGroupController::class, 'suggestName'])->name('variants.name');
            Route::post('variants', [ProductGroupController::class, 'store'])->name('variants.store');
            Route::get('variants/{group}/edit', [ProductGroupController::class, 'edit'])->whereNumber('group')->name('variants.edit');
            Route::put('variants/{group}', [ProductGroupController::class, 'update'])->whereNumber('group')->name('variants.update');
            Route::delete('variants/{group}', [ProductGroupController::class, 'destroy'])->whereNumber('group')->name('variants.destroy');
        });

        // Placement is its own ability (§2.7): who may decide what a storefront SHOWS.
        Route::middleware([
            'can:'.Role::MANAGE_PLACEMENT,
            EnsureStorefrontScope::with(Role::MANAGE_PLACEMENT),
        ])->group(function (): void {
            Route::get('storefronts/{storefront}/placement', [PlacementController::class, 'index'])->name('placement.index');
            Route::put('storefronts/{storefront}/placement/{product}', [PlacementController::class, 'update'])->name('placement.update');
            Route::post('storefronts/{storefront}/placement/bulk', [PlacementController::class, 'bulk'])->name('placement.bulk');
            Route::post('storefronts/{storefront}/placement/category/{category}/sort', [PlacementController::class, 'sort'])->name('placement.sort');
        });

        /*
        | BANNERS -- the home slot, per storefront (wave 4D). Under MANAGE_LEGACY_CONTENT, which is
        | the ability that was always meant for the offers/banners/blogs section; offers became the
        | promotions engine, so this is the first screen the ability actually opens. Scoped like
        | placement: a banner decides what one storefront's home page SHOWS.
        */
        Route::middleware([
            'can:'.Role::MANAGE_LEGACY_CONTENT,
            EnsureStorefrontScope::with(Role::MANAGE_LEGACY_CONTENT),
        ])->group(function (): void {
            Route::get('storefronts/{storefront}/banners', [BannerController::class, 'index'])->name('banners.index');
            // Which hero this storefront's home page draws: the 3D watch or these banners (the addendum,
            // 2026-10-20). Same ability and scope as a banner — it decides what one storefront's home SHOWS.
            Route::post('storefronts/{storefront}/banners/hero', [BannerController::class, 'hero'])->name('banners.hero');
            Route::post('storefronts/{storefront}/banners', [BannerController::class, 'store'])->name('banners.store');
            Route::put('storefronts/{storefront}/banners/{banner}', [BannerController::class, 'update'])
                ->where('banner', '[0-9]+')->name('banners.update');
            Route::delete('storefronts/{storefront}/banners/{banner}', [BannerController::class, 'destroy'])
                ->where('banner', '[0-9]+')->name('banners.destroy');

            // HOME RAILS (C-1 stage 4 slice C, 2026-09-29): which product rails the home page shows,
            // in what order. Same ability and scope as banners — the other half of the home page.
            // THE GIFT GUIDE (2026-11-29): its tiles and the gift picks, per shop; the content permission, like the rails.
            Route::get('storefronts/{storefront}/gift-guide', [GiftGuideController::class, 'index'])->name('gift_guide.index');
            Route::get('storefronts/{storefront}/gift-guide/products', [ProductPickerController::class, 'search'])->name('gift_guide.products');
            Route::post('storefronts/{storefront}/gift-guide/tiles', [GiftGuideController::class, 'storeTile'])->name('gift_guide.tiles.store');
            Route::put('storefronts/{storefront}/gift-guide/tiles/{tile}', [GiftGuideController::class, 'updateTile'])->whereNumber('tile')->name('gift_guide.tiles.update');
            Route::delete('storefronts/{storefront}/gift-guide/tiles/{tile}', [GiftGuideController::class, 'destroyTile'])->whereNumber('tile')->name('gift_guide.tiles.destroy');
            Route::put('storefronts/{storefront}/gift-guide/picks', [GiftGuideController::class, 'picks'])->name('gift_guide.picks');
            Route::get('storefronts/{storefront}/home-rails', [HomeRailController::class, 'index'])->name('home_rails.index');
            // The custom rail's hand-picked products (2026-09-30) — the shared picker search.
            Route::get('storefronts/{storefront}/home-rails/products', [ProductPickerController::class, 'search'])->name('home_rails.products');
            // a brand banner's suggested three products (the brand's range) — read-only, for the form's picker
            Route::get('storefronts/{storefront}/home-rails/banner-picks', [HomeRailController::class, 'bannerPicks'])->name('home_rails.banner_picks');
            Route::post('storefronts/{storefront}/home-rails', [HomeRailController::class, 'store'])->name('home_rails.store');
            Route::post('storefronts/{storefront}/home-rails/order', [HomeRailController::class, 'reorder'])->name('home_rails.reorder');
            Route::put('storefronts/{storefront}/home-rails/{rail}', [HomeRailController::class, 'update'])
                ->where('rail', '[0-9]+')->name('home_rails.update');
            Route::delete('storefronts/{storefront}/home-rails/{rail}', [HomeRailController::class, 'destroy'])
                ->where('rail', '[0-9]+')->name('home_rails.destroy');

            // TIMED CAMPAIGNS (Part 2, 2026-11-05): Hot Deals and Flash Sale — one page per storefront. Same
            // ability and scope as the banners and the rails: it decides what one storefront's home shows.
            Route::get('storefronts/{storefront}/campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
            Route::get('storefronts/{storefront}/campaigns/products', [ProductPickerController::class, 'search'])->name('campaigns.products');
            // the campaign prices table's facts (2026-11-10): normal, sale, current — and cost for MANAGE_CATALOG only
            Route::get('storefronts/{storefront}/campaigns/price-facts', [CampaignController::class, 'priceFacts'])->name('campaigns.price_facts');
            Route::post('storefronts/{storefront}/campaigns', [CampaignController::class, 'store'])->name('campaigns.store');
            Route::put('storefronts/{storefront}/campaigns/{campaign}', [CampaignController::class, 'update'])
                ->where('campaign', '[0-9]+')->name('campaigns.update');
            Route::delete('storefronts/{storefront}/campaigns/{campaign}', [CampaignController::class, 'destroy'])
                ->where('campaign', '[0-9]+')->name('campaigns.destroy');

            // PAGE TEXTS (M1y, 2026-10-30): the introduction and meta description of each brand and category page.
            // Same ability and scope as banners — the storefront's words, not its catalogue.
            Route::get('storefronts/{storefront}/page-texts', [SeoTextController::class, 'index'])->name('page_texts.index');
            Route::put('storefronts/{storefront}/page-texts', [SeoTextController::class, 'update'])->name('page_texts.update');
            // one page's text as the parts its layout draws — read-only, for the edit form (item 43 B)
            Route::get('storefronts/{storefront}/page-texts/structure', [SeoTextController::class, 'structure'])->name('page_texts.structure');
            // PAGES NOT FOUND (SEO Phase 1, 2026-11-14): the addresses the shop answered 404 for, reported by its server.
            Route::get('storefronts/{storefront}/not-found', [NotFoundController::class, 'index'])->name('not_found.index');
            Route::put('storefronts/{storefront}/not-found/{entry}', [NotFoundController::class, 'update'])
                ->whereNumber('entry')->name('not_found.update');
            // VERIFIED REVIEWS (SEO Phase 5, 2026-11-14): approve or reject what customers wrote; a fresh link for WhatsApp.
            Route::get('storefronts/{storefront}/reviews', [ReviewController::class, 'index'])->name('reviews.index');
            Route::put('storefronts/{storefront}/reviews/{review}', [ReviewController::class, 'update'])->whereNumber('review')->name('reviews.update');
            // the branches' Google review links, in-store addresses and WhatsApp messages (2026-11-17)
            Route::put('storefronts/{storefront}/reviews-branches', [ReviewController::class, 'branchesSave'])->name('reviews.branches');
            Route::post('storefronts/{storefront}/reviews/requests/{reviewRequest}/whatsapp', [ReviewController::class, 'whatsapp'])
                ->whereNumber('reviewRequest')->name('reviews.whatsapp');
        });

        /*
        |--------------------------------------------------------------------------
        | ARTICLES -- item 14 (developer 2026-09-18)
        |--------------------------------------------------------------------------
        |
        | Under MANAGE_LEGACY_CONTENT, beside banners: they are the same job, which
        | is the storefront's words and pictures rather than its catalogue.
        |
        | NO {storefront} segment, unlike banners. A banner decides what one shop's
        | home page shows; an article is a piece of writing that belongs to the
        | business. The same reasoning kept promotions storefront-free (2026-09-13):
        | inventing a path segment would imply articles are partitioned per shop
        | when they are not, and it is a much smaller change to add one later than
        | to explain away one that was never true.
        */
        Route::middleware('can:'.Role::MANAGE_LEGACY_CONTENT)->group(function (): void {
            // REVIEWS, ONE PAGE FOR EVERY SHOP (2026-11-19): the shops are filtered per user inside (Roles::can per shop);
            // the moderation and the branches' save stay on the per-shop routes, under EnsureStorefrontScope
            Route::get('reviews', [ReviewController::class, 'hub'])->name('reviews.hub');
            Route::get('reviews/email-preview', [ReviewController::class, 'emailPreview'])->name('reviews.email_preview');
            Route::post('reviews/email-test', [ReviewController::class, 'emailTest'])->middleware('throttle:5,1')->name('reviews.email_test');

            Route::get('blogs', [BlogController::class, 'index'])->name('blogs.index');
            Route::get('blogs/create', [BlogController::class, 'create'])->name('blogs.create');
            Route::post('blogs', [BlogController::class, 'store'])->name('blogs.store');

            // Constrained to digits so `blogs/create` cannot be swallowed by `blogs/{blog}` --
            // the same trap `orders/export/settlement` fell into in wave 4C.
            Route::get('blogs/{blog}/edit', [BlogController::class, 'edit'])
                ->where('blog', '[0-9]+')->name('blogs.edit');
            Route::put('blogs/{blog}', [BlogController::class, 'update'])
                ->where('blog', '[0-9]+')->name('blogs.update');
            Route::put('blogs/{blog}/publish', [BlogController::class, 'publish'])
                ->where('blog', '[0-9]+')->name('blogs.publish');
            // D1 (2026-12-06): schedule / reschedule in Cairo time, and back to a draft - the same roles as the screen
            Route::put('blogs/{blog}/schedule', [BlogController::class, 'schedule'])
                ->where('blog', '[0-9]+')->name('blogs.schedule');
            Route::put('blogs/{blog}/unschedule', [BlogController::class, 'unschedule'])
                ->where('blog', '[0-9]+')->name('blogs.unschedule');
            Route::delete('blogs/{blog}', [BlogController::class, 'destroy'])
                ->where('blog', '[0-9]+')->name('blogs.destroy');
        });

        /*
        |--------------------------------------------------------------------------
        | Wave 4C — the shop floor: orders, inventory, users, payments
        |--------------------------------------------------------------------------
        |
        | ORDERS are three abilities and not one (AGENTS 2.7). Reading an order and
        | moving it forward are the day job; CANCELLING moves money and returns stock
        | to the ledger, so it is admin-only. The split is on the ROUTES, which is
        | what makes it provable by direct HTTP rather than by a hidden menu --
        | OrderAuthorizationTest posts every one of these as data-entry.
        |
        | {order} is constrained to digits so orders/export/settlement cannot be
        | swallowed by it, and the export is gated on manage-payments: a settlement
        | file is payment reconciliation, not shop-floor work.
        |
        | No {storefront} segment. An order belongs to a storefront through a column
        | added in this wave, but the SCREEN is cross-storefront by design -- the team
        | works one queue, filtered -- and inventing a path segment would imply orders
        | are partitioned when they are not.
        */
        Route::middleware('can:'.Role::VIEW_ORDERS)->group(function (): void {
            Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
            Route::get('orders/{order}', [OrderController::class, 'show'])
                ->where('order', '[0-9]+')->name('orders.show');
            // click & collect (2026-11-14): the printable slip the store keeps with a pickup parcel
            Route::get('orders/{order}/pickup/slip', [OrderController::class, 'pickupSlip'])
                ->where('order', '[0-9]+')->name('orders.pickup.slip');

            /*
            | CUSTOMERS -- the people who BUY, read-only (wave 4D).
            |
            | Two GETs and nothing else: every table it reads is LEGACY and shared with the live
            | storefront, so there is no write path to authorise. It sits under VIEW_ORDERS rather
            | than an ability of its own because everything on it is already on the order screens
            | -- it groups the same facts by person instead of by order.
            |
            | The key is `u:41` or `g:01001234567`, so the pattern admits a colon and refuses a
            | slash; a customer outside the grant's scope answers 404, never 403.
            */
            Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
            Route::get('customers/{customer}', [CustomerController::class, 'show'])
                ->where('customer', '[A-Za-z0-9:@._+-]+')->name('customers.show');

            /*
            | The ONE write on this screen (piece 6, 2026-09-22): attach a guest's orders to a
            | registered account.
            |
            | Behind MANAGE_USERS, not VIEW_ORDERS, and the difference is the whole authorisation
            | decision. Everything else here is READING facts that are already on the order screens,
            | which is why the screen sits under VIEW_ORDERS at all. This is not a read: it decides
            | that two identities are ONE PERSON, and a wrong decision hands a stranger somebody's
            | delivery addresses, telephone number and purchase history. Data-entry holds
            | VIEW_ORDERS; they must not hold this.
            |
            | The guest grouping is a HEURISTIC the screen labels as one — orders sharing a
            | telephone, or an address, or a cart token. A human confirming it is exactly what this
            | path is for.
            */
            Route::post('customers/{customer}/attach', [CustomerController::class, 'attach'])
                ->where('customer', '[A-Za-z0-9:@._+-]+')
                ->middleware('can:'.Role::MANAGE_USERS)
                ->name('customers.attach');
        });

        Route::put('orders/{order}/status', [OrderController::class, 'advance'])
            ->where('order', '[0-9]+')
            ->middleware('can:'.Role::MANAGE_ORDER_FULFILMENT)->name('orders.advance');

        // Pickup (click & collect, 2026-11-14): ready, the one extension, and the hand-over against the code are
        // FORWARD moves of the shop floor, so they take the fulfilment ability; none returns stock. Expiry is the
        // scheduled orders:expire-pickups, and a team cancel is the ordinary cancel route below.
        Route::post('orders/{order}/pickup/ready', [OrderController::class, 'pickupReady'])
            ->where('order', '[0-9]+')
            ->middleware('can:'.Role::MANAGE_ORDER_FULFILMENT)->name('orders.pickup.ready');
        Route::post('orders/{order}/pickup/extend', [OrderController::class, 'pickupExtend'])
            ->where('order', '[0-9]+')
            ->middleware('can:'.Role::MANAGE_ORDER_FULFILMENT)->name('orders.pickup.extend');
        Route::post('orders/{order}/pickup/collect', [OrderController::class, 'pickupCollect'])
            ->where('order', '[0-9]+')
            ->middleware('can:'.Role::MANAGE_ORDER_FULFILMENT)->name('orders.pickup.collect');

        // Pickups awaiting confirmation (29 Dec 2026): the list of one shop, Confirm, and the one cancel the entry team
        // holds - only while the pickup is still awaiting (PickupChecks claims it); every other cancel is the route below.
        Route::middleware([
            'can:'.Role::MANAGE_ORDER_FULFILMENT,
            EnsureStorefrontScope::with(Role::MANAGE_ORDER_FULFILMENT),
        ])->group(function (): void {
            Route::get('storefronts/{storefront}/pickup-checks', [PickupChecksController::class, 'index'])->name('pickup_checks.index');
            Route::post('storefronts/{storefront}/pickup-checks/{order}/confirm', [PickupChecksController::class, 'confirm'])
                ->where('order', '[0-9]+')->name('pickup_checks.confirm');
            Route::post('storefronts/{storefront}/pickup-checks/{order}/cancel', [PickupChecksController::class, 'cancel'])
                ->where('order', '[0-9]+')->name('pickup_checks.cancel');
        });

        // Cancel: money and stock. Admin only, and the stock return goes through
        // InventoryService inside OrderFulfilment::cancel() -- never a column write.
        Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])
            ->where('order', '[0-9]+')
            ->middleware('can:'.Role::CANCEL_ORDERS)->name('orders.cancel');

        // One watch came back: its own free perfume goes back on the shelf (30 Dec 2026). Stock, so the cancel ability.
        Route::post('orders/{order}/gifts/{item}/return', [OrderController::class, 'returnGift'])
            ->where('order', '[0-9]+')->where('item', '[0-9]+')
            ->middleware('can:'.Role::CANCEL_ORDERS)->name('orders.gifts.return');

        // Clearing a payment finding is MONEY work, so it sits behind manage-payments rather
        // than the fulfilment ability (review 🔴-1, 2026-09-13).
        Route::post('orders/{order}/findings/{finding}/resolve', [OrderController::class, 'resolveFinding'])
            ->where('order', '[0-9]+')->where('finding', '[0-9]+')
            ->middleware('can:'.Role::MANAGE_PAYMENTS)->name('orders.findings.resolve');

        // The settlement CSV (3.9.6): one row per payment ATTEMPT, seven columns.
        Route::get('orders/export/settlement', [OrderController::class, 'settlement'])
            ->middleware('can:'.Role::MANAGE_PAYMENTS)->name('orders.settlement');

        /*
        | INVENTORY. Data-entry adjusts stock (2.7) and every movement goes through
        | InventoryService -- the screen cannot write a column and neither can anyone
        | else (AGENTS 3). The LEDGER is read-only for every role: there is no route
        | that edits or deletes a movement, and InventoryAuthorizationTest asserts
        | the absence rather than trusting it.
        */
        Route::middleware('can:'.Role::MANAGE_INVENTORY)->group(function (): void {
            Route::get('inventory', [InventoryController::class, 'index'])->name('inventory.index');
            Route::get('inventory/ledger', [InventoryController::class, 'ledger'])->name('inventory.ledger');
            Route::get('inventory/reconciliation', [InventoryController::class, 'reconciliation'])->name('inventory.reconciliation');
            Route::post('inventory/adjust', [InventoryController::class, 'adjust'])->name('inventory.adjust');
            /*
            | Bulk stock work on the SELECTED rows (6.3, 2026-09-20). Throttled and capped at
            | 100 ids in the controller: this writes the ledger, where every movement is
            | permanent and signed, so the blast radius is bounded on purpose. There is
            | deliberately no "apply to all matching" here, unlike the products list.
            */
            Route::post('inventory/bulk', [InventoryController::class, 'bulk'])
                ->middleware('throttle:30,1')->name('inventory.bulk');
        });

        /*
        | USERS AND ROLES -- admin only, promised in 4A.
        |
        | Grants, AND account creation as of 2026-09-20 (AGENTS 2.18). Until then this
        | screen never touched the shared users table and told the operator accounts were
        | made "on the storefront or in the old dashboard" -- a workflow with nowhere to
        | happen once the legacy host was unreachable, which meant nobody could be
        | onboarded at all. The create route writes through DashboardAccounts, the single
        | permitted door; it still never EDITS or DELETES an account.
        |
        | The artisan command stays the bootstrap path, for the case where nobody has a
        | grant yet and therefore nobody can open this.
        */
        Route::middleware('can:'.Role::MANAGE_USERS)->group(function (): void {
            Route::get('users', [UserRoleController::class, 'index'])->name('users.index');
            Route::post('users', [UserRoleController::class, 'storeAccount'])
                ->middleware('throttle:20,1')->name('users.store');
            Route::post('users/grants', [UserRoleController::class, 'store'])->name('users.grants.store');
            Route::delete('users/grants/{grant}', [UserRoleController::class, 'destroy'])
                ->where('grant', '[0-9]+')->name('users.grants.destroy');
        });

        /*
        | MEDIA CLEANUP -- its OWN ability, held by nobody until granted (review, 2026-09-15).
        |
        | `manage-settings` was the wrong gate: every administrator holds it, and this button
        | removes files the LIVE legacy storefront is still serving, with no undo. `MANAGE_MEDIA_PRUNE`
        | is in `Role::RESTRICTED`, so `Gate::before` does not hand it to admins either -- the screen
        | and both routes are absent and refused for everyone until:
        |
        |     php artisan manage:role grant <email> media_pruner
        */
        Route::middleware('can:'.Role::MANAGE_MEDIA_PRUNE)->group(function (): void {
            Route::get('media/prune', [MediaPruneController::class, 'index'])->name('media.prune');
            Route::delete('media/prune', [MediaPruneController::class, 'destroy'])->name('media.prune.destroy');
        });

        /*
        | PAYMENTS -- DEVELOPER ONLY since 2026-11-29 (Role::DEVELOPER_ONLY; an administrator is
        | answered 403; was admin only, 3.9.7), scoped to one storefront at a time, never a
        | global cross-storefront list. Credential fields are WRITE-ONLY everywhere
        | below: they render empty, blank means "keep", and no stored secret is ever
        | put in a prop (PaymentSecrecyTest).
        */
        Route::middleware([
            'can:'.Role::MANAGE_PAYMENT_SETUP,
            EnsureStorefrontScope::with(Role::MANAGE_PAYMENT_SETUP),
        ])->group(function (): void {
            Route::get('storefronts/{storefront}/payments', [PaymentSettingsController::class, 'index'])->name('payments.index');
            Route::post('storefronts/{storefront}/payments/providers', [PaymentSettingsController::class, 'storeProvider'])->name('payments.providers.store');
            Route::put('storefronts/{storefront}/payments/providers/{provider}', [PaymentSettingsController::class, 'updateProvider'])
                ->where('provider', '[0-9]+')->name('payments.providers.update');
            Route::delete('storefronts/{storefront}/payments/providers/{provider}', [PaymentSettingsController::class, 'destroyProvider'])
                ->where('provider', '[0-9]+')->name('payments.providers.destroy');

            // a short-lived pass to the shop's checkout for THIS person: a contract in TEST mode is listed there (30 Dec 2026)
            Route::post('storefronts/{storefront}/payments/test-checkout', [PaymentSettingsController::class, 'testCheckout'])->name('payments.test-checkout');

            Route::post('storefronts/{storefront}/payments/methods', [PaymentSettingsController::class, 'storeMethod'])->name('payments.methods.store');
            Route::put('storefronts/{storefront}/payments/methods/{method}', [PaymentSettingsController::class, 'updateMethod'])
                ->where('method', '[0-9]+')->name('payments.methods.update');
            Route::delete('storefronts/{storefront}/payments/methods/{method}', [PaymentSettingsController::class, 'destroyMethod'])
                ->where('method', '[0-9]+')->name('payments.methods.destroy');
            // The MERGED ordering screen: sort is storefront-wide, so the admin drags one list
            // across every provider, exactly as the customer will see it (3.9.7).
            Route::post('storefronts/{storefront}/payments/order', [PaymentSettingsController::class, 'reorder'])->name('payments.order');
            // The PICTURE of one method's badge (Part 7, 2026-11-05). {method} is a method KEY here, not a
            // row id: a badge belongs to the key, whichever contract offers it.
            Route::put('storefronts/{storefront}/payments/badges/{method}', [PaymentBadgeController::class, 'update'])
                ->where('method', '[a-z0-9_]+')->name('payments.badges.update');
        });

        /*
        |--------------------------------------------------------------------------
        | PROMOTIONS -- admin only (study §3.16.6), and NOT per storefront in the URL
        |--------------------------------------------------------------------------
        |
        | A rule is authored ONCE and the operator ticks which storefronts it applies to, exactly
        | like product placement (developer decision 2026-09-13). So there is no `{storefront}`
        | segment: partitioning the screen by storefront would mean authoring the same promotion
        | twice, which is the shape this model was chosen to avoid.
        |
        | `manage-promotions` is admin-only and absent from data-entry's abilities: a promotion
        | moves money and gives away stock, the same reasoning that keeps `cancel-orders` from them.
        */
        /*
        | SPIN THE WHEEL (2026-11-07): the read-only list of spins (phones masked), the totals and the one on/off
        | switch, per storefront. Under the promotions ability — a wheel code is a discount code — and scoped to
        | the storefront like the campaigns, because the switch is a setting of one storefront.
        */
        Route::middleware([
            'can:'.Role::MANAGE_PROMOTIONS,
            EnsureStorefrontScope::with(Role::MANAGE_PROMOTIONS),
        ])->group(function (): void {
            Route::get('storefronts/{storefront}/wheel', [WheelController::class, 'index'])->name('wheel.index');
            Route::post('storefronts/{storefront}/wheel/switch', [WheelController::class, 'toggle'])->name('wheel.switch');
            // the prizes and the terms (2026-11-08): the segments, the validity, the minimum — one save, all or nothing
            Route::put('storefronts/{storefront}/wheel/prizes', [WheelController::class, 'prizes'])->name('wheel.prizes');
            // a new round (2026-11-08): everybody may spin again; the old round's codes keep their terms
            Route::post('storefronts/{storefront}/wheel/round', [WheelController::class, 'round'])->name('wheel.round');
        });

        /*
        | THE GIFT OFFER (29 Dec 2026): a watch above a price, one free perfume. The entry team and administrators.
        */
        Route::middleware([
            'can:'.Role::MANAGE_GIFT_OFFER,
            EnsureStorefrontScope::with(Role::MANAGE_GIFT_OFFER),
        ])->group(function (): void {
            Route::get('storefronts/{storefront}/gift-offer', [GiftOfferController::class, 'index'])->name('gift_offer.index');
            Route::put('storefronts/{storefront}/gift-offer', [GiftOfferController::class, 'update'])->name('gift_offer.update');
            // the picker's search, perfumes only
            Route::get('storefronts/{storefront}/gift-offer/products', [ProductPickerController::class, 'search'])->defaults('family', 'perfume')->name('gift_offer.products');
        });

        /*
        | THE AD CATALOG (2 Jan 2027): what Meta and Google receive. Administrators and the developer, per shop.
        */
        Route::middleware([
            'can:'.Role::MANAGE_AD_CATALOG,
            EnsureStorefrontScope::with(Role::MANAGE_AD_CATALOG),
        ])->prefix('storefronts/{storefront}/ad-catalog')->name('ad_catalog.')->group(function (): void {
            Route::get('/', [AdCatalogController::class, 'index'])->name('index');
            Route::get('status', [AdCatalogController::class, 'status'])->name('status');
            Route::post('refresh', [AdCatalogController::class, 'refresh'])->name('refresh');
            Route::post('bulk', [AdCatalogController::class, 'bulk'])->name('bulk');
            Route::put('allow', [AdCatalogController::class, 'allow'])->name('allow');
            Route::get('rules/count', [AdCatalogController::class, 'ruleCount'])->name('rules.count');
            Route::post('rules', [AdCatalogController::class, 'storeRule'])->name('rules.store');
            Route::delete('rules/{rule}', [AdCatalogController::class, 'destroyRule'])->whereNumber('rule')->name('rules.destroy');
            Route::get('items/{product}', [AdCatalogController::class, 'preview'])->whereNumber('product')->name('items.preview');
            Route::put('items/{product}', [AdCatalogController::class, 'update'])->whereNumber('product')->name('items.update');
        });

        /*
        | PICK UP IN STORE (click & collect, 2026-11-14): the switch, the terms and the stores of one storefront. Under the
        | storefronts ability — the stores and the switch are the shop's own configuration — and scoped to the storefront.
        */
        Route::middleware([
            'can:'.Role::MANAGE_STOREFRONTS,
            EnsureStorefrontScope::with(Role::MANAGE_STOREFRONTS),
        ])->group(function (): void {
            Route::get('storefronts/{storefront}/pickup', [PickupController::class, 'index'])->name('pickup.index');
            // CART ADD-ONS (2026-11-29): what the cart offers for a fixed price, once per order (gift wrapping first).
            // The team's page, administrators only (a price is money), scoped to the shop like its neighbours here.
            Route::get('storefronts/{storefront}/addons', [AddonController::class, 'index'])->name('addons.index');
            Route::post('storefronts/{storefront}/addons', [AddonController::class, 'store'])->name('addons.store');
            Route::put('storefronts/{storefront}/addons/{addon}', [AddonController::class, 'update'])->whereNumber('addon')->name('addons.update');
            Route::delete('storefronts/{storefront}/addons/{addon}', [AddonController::class, 'destroy'])->whereNumber('addon')->name('addons.destroy');
            Route::post('storefronts/{storefront}/pickup/switch', [PickupController::class, 'toggle'])->name('pickup.switch');
            Route::put('storefronts/{storefront}/pickup/terms', [PickupController::class, 'terms'])->name('pickup.terms');
            Route::put('storefronts/{storefront}/pickup/stores', [PickupController::class, 'stores'])->name('pickup.stores');
        });

        Route::middleware(['can:'.Role::MANAGE_PROMOTIONS])->group(function (): void {
            Route::get('promotions', [PromotionController::class, 'index'])->name('promotions.index');
            Route::get('promotions/create', [PromotionController::class, 'create'])->name('promotions.create');
            // Search and preview come BEFORE `{promotion}` so neither is swallowed by the
            // numeric-id route; both are POST/GET reads that write nothing permanent.
            Route::get('promotions/products', [PromotionController::class, 'search'])->name('promotions.products');
            Route::post('promotions/preview', [PromotionController::class, 'preview'])->name('promotions.preview');
            // one click on the offers list (the offer builder, 2026-11-19): pause, start again, end now, duplicate
            Route::post('promotions/{promotion}/pause', [PromotionController::class, 'pause'])->whereNumber('promotion')->name('promotions.pause');
            Route::post('promotions/{promotion}/resume', [PromotionController::class, 'resume'])->whereNumber('promotion')->name('promotions.resume');
            Route::post('promotions/{promotion}/end', [PromotionController::class, 'end'])->whereNumber('promotion')->name('promotions.end');
            Route::post('promotions/{promotion}/duplicate', [PromotionController::class, 'duplicate'])->whereNumber('promotion')->name('promotions.duplicate');
            Route::post('promotions', [PromotionController::class, 'store'])->name('promotions.store');
            Route::get('promotions/{promotion}', [PromotionController::class, 'edit'])
                ->where('promotion', '[0-9]+')->name('promotions.edit');
            Route::put('promotions/{promotion}', [PromotionController::class, 'update'])
                ->where('promotion', '[0-9]+')->name('promotions.update');
            Route::delete('promotions/{promotion}', [PromotionController::class, 'destroy'])
                ->where('promotion', '[0-9]+')->name('promotions.destroy');
        });

        /*
         * THE ACTIVITY LOG (wave 4D) — read-only, and administrator-only.
         *
         * One GET. There is deliberately no edit and no delete, not even for an admin: a log
         * somebody can change answers nothing, and the absence of the route is the guarantee.
         *
         * Admin-only because it shows what every named person did — a management view, not a
         * working one.
         */
        Route::middleware('can:'.Role::MANAGE_USERS)->group(function (): void {
            Route::get('activity', [ActivityController::class, 'index'])->name('activity.index');
        });

        // Brands and the lookup lists. Catalogue-wide, not per storefront: a colour is a
        // colour on every storefront (D3, the shared catalogue).
        Route::middleware('can:'.Role::MANAGE_CATALOG)->group(function (): void {
            Route::get('lookups/{list}', [LookupController::class, 'index'])->name('lookups.index');
            Route::post('lookups/{list}', [LookupController::class, 'store'])->name('lookups.store');
            Route::put('lookups/{list}/{id}', [LookupController::class, 'update'])->name('lookups.update');
            Route::delete('lookups/{list}/{id}', [LookupController::class, 'destroy'])->name('lookups.destroy');
            // 12 Dec 2026 (Michael): a brand's switch per shop - "Shown on Watchizer" / "Shown on Brand Fashion". The shop is
            // in the path; EnsureStorefrontScope and the controller both check this user's scope against THAT shop (a 404 otherwise).
            Route::put('lookups/brands/{brand}/shops/{storefront}', [BrandVisibilityController::class, 'update'])
                ->whereNumber(['brand', 'storefront'])->middleware(EnsureStorefrontScope::with(Role::MANAGE_CATALOG))
                ->name('lookups.brand_shops');

            /*
             * The units cleanup screen (wave 4D, task C3). Its own routes rather than a mode of the
             * lookup screen: a unit is not edited here, it is MERGED into another one and then
             * retired, and that is a different verb with a different refusal.
             */
            /*
             * SHIPPING (wave 4D — the handover blocker).
             *
             * The LIST is inside the catalogue group so data-entry reach it: the delivery price is
             * something they quote on the telephone. Every WRITE is wrapped again in
             * `can:manage-shipping` below, because the price is money — the same split the orders
             * export settled (screen for both roles, act for administrators).
             */
            Route::get('shipping', [ShippingController::class, 'index'])->name('shipping.index');

            Route::middleware('can:'.Role::MANAGE_SHIPPING)->group(function (): void {
                Route::post('shipping', [ShippingController::class, 'store'])->name('shipping.store');
                // one shop's free-shipping threshold (2026-11-29: the administrators' field of the Storefronts page)
                Route::put('shipping/free-over/{storefront}', [ShippingController::class, 'freeOver'])
                    ->middleware(EnsureStorefrontScope::with(Role::MANAGE_SHIPPING))->name('shipping.free_over');
                Route::put('shipping/{city}', [ShippingController::class, 'update'])
                    ->where('city', '[0-9]+')->name('shipping.update');
                Route::delete('shipping/{city}', [ShippingController::class, 'destroy'])
                    ->where('city', '[0-9]+')->name('shipping.destroy');
            });

            Route::get('units', [UnitController::class, 'index'])->name('units.index');
            Route::post('units/merge', [UnitController::class, 'merge'])->name('units.merge');
            Route::post('units/{unit}/retire', [UnitController::class, 'retire'])
                ->where('unit', '[0-9]+')->name('units.retire');
            Route::post('units/{unit}/restore', [UnitController::class, 'restore'])
                ->where('unit', '[0-9]+')->name('units.restore');
        });
    });
});

// Legacy Watchizer sitemap contract (CLEAN_CORE_STUDY §3.3, §6.4): the Next.js rewrite fetches
// `/en/sitemap.xml`; the bare path 302s to the negotiated locale exactly like the legacy host.
// Not Inertia responses: the dashboard middleware would add `Vary: X-Inertia`, which the legacy host never sends.
//
// B8 (2026-10-01): no session, cookie or CSRF middleware on ANY sitemap route. Every crawl used to
// open a session and get an XSRF-TOKEN and a session cookie back — a session nobody uses, and a
// response no cache could keep. `SitemapCookieTest` holds every sitemap route to no Set-Cookie.
$sitemapBare = [
    HandleInertiaRequests::class, SetDashboardLocale::class,
    EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class,
    ShareErrorsFromSession::class, PreventRequestForgery::class,
];
// THE ELEGANCE COMPANY PAGE (2026-11-21): `/` (English) and `/ar` (Arabic) on eleganceeg.com, where `/` used to redirect
// to the dashboard. Static: the language is the route's default, nothing is read from the request, nothing is written.
// No session, cookie or CSRF middleware (the same list the sitemaps drop), and the page's own security headers
// (EleganceHeaders: CSP default-src 'none', no framing, no X-Powered-By). Staff reach the dashboard at /manage.
Route::get('/', EleganceController::class)->defaults('locale', 'en')->withoutMiddleware($sitemapBare)->middleware(EleganceHeaders::class)->name('elegance');
Route::get('/ar', EleganceController::class)->defaults('locale', 'ar')->withoutMiddleware($sitemapBare)->middleware(EleganceHeaders::class)->name('elegance.ar');

Route::get('/sitemap.xml', [SitemapCompatController::class, 'redirect'])->withoutMiddleware($sitemapBare);
Route::get('/{locale}/sitemap.xml', [SitemapCompatController::class, 'show'])->where('locale', '[a-z]{2}')->withoutMiddleware($sitemapBare);
// The shop's sitemaps per language (S-AR stage 3): an index plus one urlset per language, served to
// Google as watchizereg.com/sitemap.xml and /sitemaps/{en,ar}.xml through the storefront's rewrites.
// The API host's .htaccess needs `/sitemaps/(index|en|ar).xml` on its allow-list (runbook §4.1.1).
Route::get('/sitemaps/index.xml', [SitemapCompatController::class, 'localeIndex'])->withoutMiddleware($sitemapBare);
Route::get('/sitemaps/{locale}.xml', [SitemapCompatController::class, 'localeUrlset'])->where('locale', '[a-z]{2}')->withoutMiddleware($sitemapBare);

// The Meta catalogue feed per storefront (2026-10-10): the file `feeds:meta` wrote, served — never
// built on a request. Cookieless like the sitemaps; the token in the path is the only credential.
// On the API host's allow-list (runbook §4.1.1), or Apache 404s it while every local test passes.
Route::get('/feeds/meta/{storefront}/{token}.csv', [MetaFeedController::class, 'show'])
    ->where(['storefront' => '[a-z0-9-]+', 'token' => '[A-Za-z0-9]{40}'])->withoutMiddleware($sitemapBare);

// The Google Merchant (Shopping) feed per storefront (2026-11-11, D-9): the same shape — the file
// `feeds:google` wrote, served; on the API host's allow-list (runbook §4.1.1) like the Meta feed.
Route::get('/feeds/google/{storefront}/{token}.tsv', [GoogleFeedController::class, 'show'])
    ->where(['storefront' => '[a-z0-9-]+', 'token' => '[A-Za-z0-9]{40}'])->withoutMiddleware($sitemapBare);

// The stock-alert e-mail's "stop" link (2026-10-01), on the API host (allow-list, runbook §4.1.1).
// Cookieless like the sitemaps, and no CSRF token: the token in the path IS the authority, and a
// GET only shows the button — link scanners open links, so only the POST cancels.
Route::get('/stock-alerts/stop/{token}', [StockAlertController::class, 'stopPage'])->where('token', '[A-Za-z0-9]{40}')->withoutMiddleware($sitemapBare);
Route::post('/stock-alerts/stop/{token}', [StockAlertController::class, 'stop'])->where('token', '[A-Za-z0-9]{40}')->withoutMiddleware($sitemapBare);
// The re-engagement e-mail's unsubscribe (2026-10-01): same shape — GET shows a button, POST (also a
// mail app's one-click) unsubscribes. The HMAC in the path is the authority. On the allow-list.
Route::get('/unsubscribe/{send}/{signature}', [UnsubscribeController::class, 'page'])->where(['send' => '[0-9]+', 'signature' => '[a-f0-9]{40}'])->withoutMiddleware($sitemapBare);
Route::post('/unsubscribe/{send}/{signature}', [UnsubscribeController::class, 'unsubscribe'])->where(['send' => '[0-9]+', 'signature' => '[a-f0-9]{40}'])->withoutMiddleware($sitemapBare);
