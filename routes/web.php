<?php

use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\JoinController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\MagicLoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\Auth\WhatsappLoginController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CustomerCompanyController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerPersonalController;
use App\Http\Controllers\Customers\AgendaEntryController;
use App\Http\Controllers\Customers\ConversationHighlightController;
use App\Http\Controllers\Customers\ConversationInsightController;
use App\Http\Controllers\Customers\ConversationShareController;
use App\Http\Controllers\Customers\CustomerRecommendationController;
use App\Http\Controllers\Customers\DealController;
use App\Http\Controllers\Customers\InteractionController;
use App\Http\Controllers\FollowUpController;
use App\Http\Controllers\LinkedDeviceController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\NoticeLinkController;
use App\Http\Controllers\Organization\JoinLinkController;
use App\Http\Controllers\Organization\MemberController;
use App\Http\Controllers\Organization\OrganizationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfileEmailController;
use App\Http\Controllers\SharedConversationController;
use App\Http\Controllers\Superadmin\AuditController;
use App\Http\Controllers\Superadmin\ConsoleController;
use App\Http\Controllers\Superadmin\SupportController;
use App\Http\Controllers\WaitlistController;
use App\Http\Controllers\WhatsApp\EmbeddedSignupController;
use App\Http\Controllers\WhatsApp\WhatsAppDemoController;
use App\Http\Controllers\WhatsApp\WhatsAppWebhookController;
use App\Http\Middleware\EnsureSuperadmin;
use App\Http\Middleware\VerifyWhatsAppWebhookSignature;
use Illuminate\Support\Facades\Route;

// Guest routes
Route::middleware('guest')->group(function () {
    Route::get('register', [RegisterController::class, 'create'])->name('register.create');

    Route::get('login', [LoginController::class, 'create'])->name('login.create');
    Route::post('login', [LoginController::class, 'store'])->middleware('throttle:5,1')->name('login.store');

    // The second factor, answered on the person's own WhatsApp. Still `guest`:
    // nothing about the session has been granted at this point — what the
    // session holds is the intent to sign in, and `status` is the only thing
    // that can turn it into a session.
    // Signing in from the handset alone. Throttled per IP: each call holds a
    // code open in the cache for ten minutes.
    Route::post('login/whatsapp', [LoginController::class, 'storeWhatsapp'])
        ->middleware('throttle:10,1')
        ->name('login.whatsapp.store');

    Route::get('login/whatsapp', [WhatsappLoginController::class, 'create'])->name('login.whatsapp.create');
    Route::get('login/whatsapp/status', [WhatsappLoginController::class, 'status'])
        ->middleware('throttle:60,1')
        ->name('login.whatsapp.status');

    // The link the WhatsApp sign-up ends with. The GET only asks; the POST
    // spends the link and signs in (MagicLoginLink).
    Route::get('login/link/{token}', [MagicLoginController::class, 'show'])
        ->where('token', '[A-Za-z0-9]{48}')
        ->name('login.link.show');
    Route::post('login/link/{token}', [MagicLoginController::class, 'store'])
        ->where('token', '[A-Za-z0-9]{48}')
        ->middleware('throttle:10,1')
        ->name('login.link.store');

    Route::get('forgot-password', [ForgotPasswordController::class, 'create'])->name('password.request');
    Route::post('forgot-password', [ForgotPasswordController::class, 'store'])->name('password.email');

    Route::get('reset-password/{token}', [ResetPasswordController::class, 'create'])->name('password.reset');
    Route::post('reset-password', [ResetPasswordController::class, 'store'])->name('password.update');
});

// Team invitation — where an invited member sets their own password.
//
// Deliberately outside the `guest` group: somebody already signed in on another
// account in the same browser must not be redirected away from their invitation.
//
// `signed` is the whole authorization, and both verbs need it. Route model
// binding here runs with no tenant, and BelongsToOrganization's global scope adds
// no constraint without one — unsigned, this would resolve any user by id and set
// their password. GET and POST share the URI so one signature covers both.
Route::middleware('signed')->group(function () {
    Route::get('convite/{user}', [InvitationController::class, 'create'])
        ->whereNumber('user')
        ->name('invitation.create');

    Route::post('convite/{user}', [InvitationController::class, 'store'])
        ->whereNumber('user')
        ->name('invitation.store');
});

// A team's permanent join link — a page whose only action is the WhatsApp link
// carrying `ENTRAR <code>`. Joining happens in that conversation, on the
// handset; the page creates nothing.
//
// Outside the `guest` group: somebody already signed in on another account in
// the same browser must not be redirected away from a link a colleague just
// sent them — the page tells them the move happens on the handset.
//
// Constrained to the alphabet `OrganizationInvite` mints from, so a mistyped or
// probed URL is a 404 at the router rather than a database lookup.
Route::get('entrar/{code}', [JoinController::class, 'create'])
    ->where('code', '[A-Z0-9]{12}')
    ->name('join.create');

// A shared conversation link (ConversationSharing): somebody's selection of
// their own messages with one customer. Outside `guest` and `auth` alike —
// anybody holding it may open it, signed in or not, and opening it changes
// nothing about who they are. The GET shows no words. The POST carries the
// token in its body and never in its path, because a support visit records the
// path of every non-GET request (GuardSupportSession).
Route::get('conversa/{token}', [SharedConversationController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{48}')
    ->middleware('throttle:30,1')
    ->name('shared-conversation.show');
Route::post('conversa', [SharedConversationController::class, 'store'])
    ->middleware('throttle:30,1')
    ->name('shared-conversation.open');

// WhatsApp — public Cloud API webhook. GET is Meta's verification when
// registering the URL; POST receives the events and validates the
// X-Hub-Signature-256. CSRF-exempt in bootstrap/app.php.
Route::prefix('whatsapp/webhook')->name('whatsapp.webhook.')->group(function () {
    Route::get('/', [WhatsAppWebhookController::class, 'verify'])->name('verify');

    Route::post('/', [WhatsAppWebhookController::class, 'receive'])
        ->middleware(VerifyWhatsAppWebhookSignature::class)
        ->name('receive');
});

// WhatsApp Cloud API — Meta's App Review evidence screen. It operates AKOP Pro's
// own credentials (`services.whatsapp.token`): a message or a template created
// there spends the platform's number, not the organization's. So it is AKOP
// Pro's support tool rather than a screen of the product, and sits behind
// `EnsureSuperadmin` *instead of* `auth`, like `/components` below and for the
// same reason — anybody else gets a 404, not a redirect or a 403 that says the
// page exists. People connect their numbers from the setup card on the home.
// It sits before the group holding the catch-all profile route.
Route::middleware(EnsureSuperadmin::class)->prefix('whatsapp')->name('whatsapp.')->group(function () {
    Route::get('/', [WhatsAppDemoController::class, 'index'])->name('demo.index');
    Route::post('messages', [WhatsAppDemoController::class, 'sendMessage'])->name('demo.messages.store');
    Route::post('templates', [WhatsAppDemoController::class, 'storeTemplate'])->name('demo.templates.store');
    Route::post('log/clear', [WhatsAppDemoController::class, 'clearLog'])->name('demo.log.clear');
    Route::get('messages/log', [WhatsAppDemoController::class, 'messageLog'])->name('demo.messages.log');
});

// The two Embedded Signup popup endpoints (session and completion; there is no
// browser return) — renewing a line already connected through Coexistence, from
// the setup card on the home, by an administrator or by the line's own holder
// (`WhatsappAccountPolicy::renew`). A new number connects through the direct connection.
Route::middleware('auth')->prefix('whatsapp')->name('whatsapp.')->group(function () {
    // Embedded Signup through the popup (JS SDK) — the only flow Meta accepts
    // for Coexistence. `session` is the session logging App Review requires;
    // `finish` receives the code and connects the account.
    Route::post('signup/session', [EmbeddedSignupController::class, 'session'])->name('signup.session');
    Route::post('signup/finish', [EmbeddedSignupController::class, 'finish'])->name('signup.finish');
});

// AKOP Pro's own support console — not a customer-facing area, and not linked
// from anywhere in the navigation.
//
// **`auth` is deliberately not here, and `EnsureSuperadmin` is not merely an
// authorization check on top of it — it is the whole door.** `auth` redirects a
// guest to the login page, and that redirect is an answer: it says something
// exists here worth signing in for. The middleware requires a signed-in user
// *and* the gate, and answers 404 to everything else, so the prefix does not
// exist for anybody who is not a superadmin.
//
// Listing `auth` first would not have fixed it either: `Authenticate` is in the
// framework's middleware priority list and would be sorted ahead of ours
// regardless of the order written here. The test that a guest gets 404 rather
// than 302 is what holds this.
Route::middleware([EnsureSuperadmin::class])
    ->prefix('superadmin')
    ->name('superadmin.')
    ->group(function () {
        Route::get('/', [ConsoleController::class, 'index'])->name('index');

        // An integer and not `{organization}`: implicit binding would run under
        // RLS and resolve nothing but the support agent's own organization.
        // AKOP Pro's own support record, read as visits. Filtered to one
        // organization with ?organizacao=, which is how the organization page
        // links into it.
        Route::get('registro', [AuditController::class, 'index'])->name('audit');

        Route::get('organizacoes/{organizationId}', [ConsoleController::class, 'show'])
            ->whereNumber('organizationId')
            ->name('organizations.show');

        // Support mode. Entering confirms the agent's own password inside the
        // request (see EnterOrganizationRequest); leaving and unlocking edits
        // are separate acts because they are separate lines in the audit log.
        // `GuardSupportSession` exempts the last two by name — refusing them
        // while read-only would trap the agent inside the visit.
        Route::post('organizacoes/{organizationId}/entrar', [SupportController::class, 'store'])
            ->whereNumber('organizationId')
            ->name('support.store');
        Route::delete('suporte', [SupportController::class, 'destroy'])->name('support.destroy');
        Route::post('suporte/edicao', [SupportController::class, 'writes'])->name('support.writes');
    });

// Organization management: data, team (salespeople) and WhatsApp numbers.
// Before the group with the profile catch-all.
Route::middleware('auth')->prefix('organization')->name('organization.')->group(function () {
    Route::get('/', [OrganizationController::class, 'index'])->name('index');
    Route::patch('/', [OrganizationController::class, 'update'])->name('update');

    // The LGPD decision about the Coexistence history — deliberately separate
    // from the data PATCH: see OrganizationController::updateHistoryImport.
    // The GET returns the connect card rendered, so the connection screen lines
    // up with the database again when the tab regains focus.
    Route::get('whatsapp-history', [OrganizationController::class, 'showHistoryImport'])
        ->name('history-import.show');
    Route::patch('whatsapp-history', [OrganizationController::class, 'updateHistoryImport'])
        ->name('history-import.update');

    // The organization's permanent join link. One verb issues *and* rotates,
    // because from an administrator's side they are the same act — "give me the
    // link that works" — and `IssueJoinLink` revokes whatever it replaces, so
    // there is never a moment with two live codes.
    Route::post('join-link', [JoinLinkController::class, 'store'])->name('join-link.store');
    Route::delete('join-link', [JoinLinkController::class, 'destroy'])->name('join-link.destroy');

    Route::get('team/{member}/edit', [MemberController::class, 'editPanel'])->name('members.edit');
    Route::patch('team/{member}', [MemberController::class, 'update'])->name('members.update');
    Route::delete('team/{member}', [MemberController::class, 'destroy'])->name('members.destroy');

    // No route sets a number's owner. It used to be `numbers.update`, and
    // because a line's owner reads every message on it, an administrator could
    // assign themselves somebody else's conversations. A line belongs to
    // whoever pairs its handset (PairSellerNumber::bind()).
});

// Media — MediaLibrary's only way out. The disk is private and has no link in
// public/, so every file leaves through here, authenticated and authorized.
// Before the group with the profile catch-all.
Route::middleware('auth')
    ->get('media/{media}/{conversion?}', [MediaController::class, 'show'])
    ->whereNumber('media')
    ->whereAlpha('conversion')
    ->name('media.show');

// The button of a WhatsApp notice. No `auth`, on purpose: the controller says why.
Route::get('aviso/{send}', NoticeLinkController::class)
    ->whereNumber('send')
    ->middleware('throttle:30,1')
    ->name('notices.open');

// Real customers (the sandbox at /sandbox/customers is a mock and still exists).
// Before the group with the profile catch-all, like organization management.
Route::get('calendar', [CalendarController::class, 'index'])
    ->middleware('auth')
    ->name('calendar.index');

// The organization's companies. Creating and editing live here; *attaching* a
// customer to one lives on the customer, by typed name — `CompanyController`
// says why the two halves are split that way.
Route::middleware('auth')->prefix('empresas')->name('companies.')->group(function () {
    Route::get('/', [CompanyController::class, 'index'])->name('index');
    Route::post('/', [CompanyController::class, 'store'])->name('store');
    Route::get('{company}', [CompanyController::class, 'show'])->whereNumber('company')->name('show');
    Route::patch('{company}', [CompanyController::class, 'update'])->whereNumber('company')->name('update');
    Route::delete('{company}', [CompanyController::class, 'destroy'])->whereNumber('company')->name('destroy');

    // Scoped, so the customer is resolved through the company: one who does not
    // belong to it is a 404 rather than a detach that quietly did nothing.
    Route::delete('{company}/clientes/{customer}', [CompanyController::class, 'detach'])
        ->whereNumber('company')
        ->whereNumber('customer')
        ->scopeBindings()
        ->name('customers.detach');
});

Route::middleware('auth')->prefix('customers')->name('customers.')->group(function () {
    Route::get('/', [CustomerController::class, 'index'])->name('index');
    // The customer palette as a dialog (#customer-palette) — the menu's
    // "Clientes" and ⌘K, on any screen. Its searches go to `index`.
    Route::get('paleta', [CustomerController::class, 'palette'])->name('palette');
    Route::get('{customer}', [CustomerController::class, 'show'])->whereNumber('customer')->name('show');

    // Registration data, edited in place (x-forms.inline-edit) on the
    // customer's content, page or panel — one field per request.
    Route::patch('{customer}', [CustomerController::class, 'update'])->whereNumber('customer')->name('update');

    // Which company this customer belongs to — a picker in a modal, and the
    // one place on the customer screen that may create a company. Four verbs
    // because the acts are four: look, search, create, attach, remove.
    Route::prefix('{customer}/empresa')->name('company.')->group(function () {
        Route::get('/', [CustomerCompanyController::class, 'edit'])->name('edit');
        Route::get('opcoes', [CustomerCompanyController::class, 'options'])->name('options');
        Route::post('/', [CustomerCompanyController::class, 'store'])->name('store');
        Route::put('{company}', [CustomerCompanyController::class, 'update'])
            ->whereNumber('company')
            ->name('update');
        Route::delete('/', [CustomerCompanyController::class, 'destroy'])->name('destroy');
    });

    // A line's owner sharing a selection of their own messages with this
    // customer — the one way somebody else reads a message's words.
    Route::prefix('{customer}/compartilhamentos')->name('shares.')->group(function () {
        Route::get('/', [ConversationShareController::class, 'create'])->name('create');
        Route::post('previa', [ConversationShareController::class, 'preview'])->name('preview');
        Route::post('/', [ConversationShareController::class, 'store'])->name('store');
        Route::delete('{conversationShare}', [ConversationShareController::class, 'destroy'])
            ->whereNumber('conversationShare')
            ->scopeBindings()
            ->name('destroy');
    });

    // The palette's preview pane — contact, deals and the conversation summary of
    // the highlighted row — and the customer in the side panel, which is
    // what every link to a customer opens (`show` is that panel, drawn open
    // over the list).
    Route::get('{customer}/preview', [CustomerController::class, 'preview'])->whereNumber('customer')->name('preview');
    Route::get('{customer}/painel', [CustomerController::class, 'panel'])->whereNumber('customer')->name('panel');

    // Tasks and events share one set of routes because they share one table and
    // one panel — the kind travels in the payload. `toggle` still refuses an
    // event; see the controller.
    Route::post('{customer}/agenda', [AgendaEntryController::class, 'store'])->name('agenda.store');
    // `{agendaEntry}` and not `{entry}`: `scopeBindings()` resolves the child
    // through the parent's relation *named after the parameter*, camelised and
    // pluralised — so `{entry}` looks for `Customer::entries()` and 500s on a
    // method nobody wrote. The controller argument has to carry the same name.
    Route::get('{customer}/agenda/{agendaEntry}', [AgendaEntryController::class, 'show'])
        ->name('agenda.show')
        ->scopeBindings();
    Route::patch('{customer}/agenda/{agendaEntry}', [AgendaEntryController::class, 'toggle'])
        ->name('agenda.toggle')
        ->scopeBindings();
    Route::put('{customer}/agenda/{agendaEntry}', [AgendaEntryController::class, 'update'])
        ->name('agenda.update')
        ->scopeBindings();
    Route::patch('{customer}/agenda/{agendaEntry}/separar', [AgendaEntryController::class, 'separate'])
        ->name('agenda.separate')
        ->scopeBindings();
    Route::delete('{customer}/agenda/{agendaEntry}', [AgendaEntryController::class, 'destroy'])
        ->name('agenda.destroy')
        ->scopeBindings();

    // "É pessoal": a chat the direct connection wrote is family, not a customer. Deletes
    // what it wrote from the seller's WhatsApp and excludes the number.
    Route::post('{customer}/pessoal', [CustomerPersonalController::class, 'store'])
        ->whereNumber('customer')
        ->name('personal.store');

    Route::post('{customer}/interactions', [InteractionController::class, 'store'])->name('interactions.store');
    Route::delete('{customer}/interactions/{interaction}', [InteractionController::class, 'destroy'])
        ->name('interactions.destroy')
        ->scopeBindings();

    Route::post('{customer}/negocios', [DealController::class, 'store'])->name('deals.store');
    Route::patch('{customer}/negocios/{deal}/won', [DealController::class, 'markWon'])
        ->name('deals.mark-won')
        ->scopeBindings();
    Route::patch('{customer}/negocios/{deal}/lost', [DealController::class, 'markLost'])
        ->name('deals.mark-lost')
        ->scopeBindings();
    Route::delete('{customer}/negocios/{deal}', [DealController::class, 'destroy'])
        ->name('deals.destroy')
        ->scopeBindings();

    // The two buttons that spend a model call per press, under one shared
    // allowance — `ai-analysis` in AppServiceProvider says why the ceiling is
    // per user and why the daily half is the one that matters. Only the POSTs:
    // `conversation-insight.show` is what `poll-slot.js` calls every couple of
    // seconds while a read runs, it costs a SELECT, and throttling it would
    // stop the page finding out about the analysis it already paid for.
    Route::post('{customer}/recomendacao', [CustomerRecommendationController::class, 'store'])
        ->middleware('throttle:ai-analysis')
        ->name('recommendation.store');
    // "Reler do zero" on "Quem é o cliente": a read that inherits nothing.
    Route::post('{customer}/conversation-insight', [ConversationInsightController::class, 'store'])
        ->middleware('throttle:ai-analysis')
        ->name('conversation-insight.store');
    Route::get('{customer}/conversation-insight', [ConversationInsightController::class, 'show'])->name('conversation-insight.show');

    // "Não é isso" on a highlight — the salesperson disagreeing with what the
    // conversation scan read. Scoped, so a highlight of another customer is a
    // 404 rather than a delete.
    Route::delete('{customer}/destaques/{conversationHighlight}', [ConversationHighlightController::class, 'destroy'])
        ->whereNumber('conversationHighlight')
        ->scopeBindings()
        ->name('highlights.destroy');
});

// "Para decidir hoje", on the home: the answers to the questions it asks about
// customers that went cold. `mensagem` spends a model call per press, so it sits
// under the same allowance as the customer screen's "Avaliar" — and before the
// `{action}` route, whose enum binding would otherwise read it as an action.
Route::middleware('auth')->prefix('acompanhamento')->name('follow-up.')->group(function () {
    Route::post('{customer}/mensagem', [FollowUpController::class, 'message'])
        ->whereNumber('customer')
        ->middleware('throttle:ai-analysis')
        ->name('message');
    Route::post('{customer}/{action}', [FollowUpController::class, 'store'])
        ->whereNumber('customer')
        ->name('store');
    Route::delete('respostas/{followUpAnswer}', [FollowUpController::class, 'destroy'])
        ->whereNumber('followUpAnswer')
        ->name('destroy');
});

// Authenticated routes
Route::middleware('auth')->group(function () {
    Route::delete('logout', [LoginController::class, 'destroy'])->name('login.destroy');

    // The app lives at akop.pro/{numeric-user-id} — no subdomain (see the
    // decision in CLAUDE.md / the landing architecture plan). It comes last in the
    // group because the segment is free (constrained to digits), like a catch-all
    // route.
    // Two segments, so it does not compete with the catch-all below — but it is
    // declared first anyway, like everything else that lives under a free
    // segment.
    // `password-check` is one counter across every route that takes the current
    // password, so an open session cannot guess it through another of them.
    Route::patch('{user}/password', [ProfileController::class, 'updatePassword'])
        ->whereNumber('user')
        ->middleware('throttle:5,1,password-check')
        ->name('profile.password.update');

    // The account's e-mail changes through a code mailed to the new address —
    // the first route asks for one, the second answers it. Throttled: the
    // first sends mail, the second guesses a six-character code.
    Route::patch('{user}/email', [ProfileEmailController::class, 'update'])
        ->whereNumber('user')
        ->middleware('throttle:5,1')
        ->name('profile.email.update');
    Route::post('{user}/email/confirmation', [ProfileEmailController::class, 'confirm'])
        ->whereNumber('user')
        ->middleware('throttle:10,1')
        ->name('profile.email.confirm');

    // For an account with no password: mails the signed link that sets the
    // first one. Throttled — it sends mail.
    Route::post('{user}/password/link', [ProfileController::class, 'sendPasswordSetupLink'])
        ->whereNumber('user')
        ->middleware('throttle:3,1')
        ->name('profile.password.link');

    // Ends every session but this one.
    Route::delete('{user}/sessions', [ProfileController::class, 'destroySessions'])
        ->whereNumber('user')
        ->name('profile.sessions.destroy');

    // The salesperson's own WhatsApp — where AKOP Pro sends notices and reads
    // commands. The pairing itself completes on Meta's webhook, not here: this
    // only issues the code and reports the state back to the card, which polls
    // while a code is outstanding.
    Route::post('{user}/whatsapp/pairing', [ProfileController::class, 'storeWhatsappPairing'])
        ->whereNumber('user')
        ->middleware('throttle:5,1,password-check')
        ->name('profile.whatsapp.pairing.store');
    Route::get('{user}/whatsapp', [ProfileController::class, 'whatsappChannel'])
        ->whereNumber('user')
        ->name('profile.whatsapp.show');
    // The setup flow itself, as the content of #focus-modal.
    Route::get('{user}/whatsapp/setup', [ProfileController::class, 'whatsappSetup'])
        ->whereNumber('user')
        ->name('profile.whatsapp.setup');
    Route::patch('{user}/whatsapp/notices', [ProfileController::class, 'updateWhatsappNotices'])
        ->whereNumber('user')
        ->name('profile.whatsapp.notices.update');

    // The second factor, opt-in and free: inbound only, so turning it on adds
    // a step to signing in and nothing to the bill.
    Route::patch('{user}/whatsapp/two-factor', [ProfileController::class, 'updateWhatsappTwoFactor'])
        ->whereNumber('user')
        ->middleware('throttle:5,1,password-check')
        ->name('profile.whatsapp.two-factor.update');
    Route::delete('{user}/whatsapp', [ProfileController::class, 'destroyWhatsappPairing'])
        ->whereNumber('user')
        ->middleware('throttle:5,1,password-check')
        ->name('profile.whatsapp.destroy');

    // The direct connection, the linked-device channel: the seller pairs their own handset
    // from the setup card. Owner-only while phase 1 runs (PairLinkedDevice).
    Route::post('{user}/linked-device', [LinkedDeviceController::class, 'store'])
        ->whereNumber('user')
        ->name('profile.linked-device.store');
    Route::delete('{user}/linked-device', [LinkedDeviceController::class, 'destroy'])
        ->whereNumber('user')
        ->name('profile.linked-device.destroy');
    Route::get('{user}/direct-connection/triage', [LinkedDeviceController::class, 'triage'])
        ->whereNumber('user')
        ->name('profile.linked-device.triage');
    Route::post('{user}/direct-connection/triage', [LinkedDeviceController::class, 'storeTriage'])
        ->whereNumber('user')
        ->name('profile.linked-device.triage.store');

    // Content for #main-modal (Modal.loadFromURLAndOpen) — "Minha conta" in the
    // header's account popover, not a page of its own.
    Route::get('{user}/edit', [ProfileController::class, 'edit'])
        ->whereNumber('user')
        ->name('profile.edit');

    Route::get('{user}', [ProfileController::class, 'show'])->whereNumber('user')->name('profile.show');
    Route::patch('{user}', [ProfileController::class, 'update'])->whereNumber('user')->name('profile.update');
});

// Public marketing site
Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('profile.show', auth()->user())
        : view('marketing.landing');
})->name('home');

Route::post('waitlist', [WaitlistController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('waitlist.store');

Route::view('privacy-policy', 'marketing.privacy')->name('marketing.privacy');
Route::view('terms-of-use', 'marketing.terms')->name('marketing.terms');
Route::view('data-deletion', 'marketing.data-deletion')->name('marketing.data-deletion');

// Component kit — showcase of the real Blade components (x-forms.*).
//
// **`EnsureSuperadmin` instead of `auth`, not on top of it** — the same
// arrangement `/superadmin` uses, and for the same reason: `auth` redirects a
// guest to the login page, and a redirect is an answer. It says something is
// there. The middleware requires a user *and* the gate, and answers 404.
//
// It is a development tool rather than a screen of the product: it renders every
// component in every state, which tells a stranger what the app is built out of
// and what it can do, and a customer opening it has found a page that does
// nothing for them. Behind plain `auth` it was one URL away for every
// salesperson in every organization.
//
// Listing `auth` first would not help even if it were wanted: `Authenticate` is
// in the framework's priority list and sorts ahead of ours regardless.
Route::middleware(EnsureSuperadmin::class)->group(function () {
    Route::view('components', 'reference.kit')->name('reference.kit');

    // The kit's inline-edit demo posts here. x-forms.inline-edit confirms through
    // the normal data-ak-ajax flow, so with no endpoint behind it the one
    // component whose whole point is the round trip would be the one component
    // nobody can try. It writes nothing, and echoes nothing back — the response
    // is a fixed string, so the demo cannot become a way to put chosen text into
    // somebody else's toast.
    Route::patch('components/demo', fn () => response()->json([
        'message' => 'Demonstração: nada foi salvo.',
        'type' => 'warning',
    ]))->name('reference.kit.demo');
});
