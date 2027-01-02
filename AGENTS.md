# SkeekS CMS MCP agent instructions

Read this file completely before changing the package.

## Package boundary and flow

`skeeks/cms-mcp` owns the MCP transport, tool registry, contracts and
MCP-specific services. It uses `skeeks/cms` models and delegates authorization
to `skeeks/cms-oauth2-server`.

```text
MCP client
  -> POST /cms/mcp
  -> McpController: bearer token and JSON-RPC
  -> McpComponent: registry and CMS RBAC
  -> CallbackTool: schema and required scope
  -> domain service: validation and operation
  -> SkeekS CMS model/storage
```

- `src/controllers/McpController.php` implements MCP JSON-RPC transport.
- `src/McpComponent.php` assembles providers, tools and permissions.
- `src/tools` contains contracts, providers and thin transport adapters.
- `src/services` contains model access, transactions, validation and serialization.
- `src/config` connects the controller, component and OAuth resource.
- `src/McpBootstrap.php` owns the URL rules of `/cms/mcp` and `/cms/rest-api`
  and puts them before all other rules (`addRules(..., false)`). Do not move
  them back into `urlManager.rules` of the config: the CMS tree rule comes
  earlier there and its fallback resolves a path by the code of its last
  part, so a site section coded `tools` captured `/cms/rest-api/tools`. Keep
  the endpoint paths: they are also the OAuth resource identifiers that
  tokens and client configurations are bound to.

The CMS core must not contain MCP controllers, tools or MCP-specific services.
The OAuth package must not contain MCP-specific resources or scopes.

## Public endpoint and Codex configuration

For every site that installs this package, the canonical MCP endpoint is based
on that site's public origin:

```text
https://<site-domain>/cms/mcp
```

The OAuth protected-resource identifier is the exact same URL. A Codex client
must therefore be configured with a site-specific MCP server key. Do not use a
generic key such as `skeeks` for project sites; name the server after the
specific site so several SkeekS CMS sites can coexist in one Codex setup. Use a
stable lowercase ASCII key derived from the domain, for example `blizco` for
`bliz.co`:

```toml
[mcp_servers.<site-key>]
url = "https://<site-domain>/cms/mcp"
oauth_resource = "https://<site-domain>/cms/mcp"
```

For `https://bliz.co/cms/mcp`, the project-scoped configuration should be:

```toml
[mcp_servers.blizco]
url = "https://bliz.co/cms/mcp"
oauth_resource = "https://bliz.co/cms/mcp"
```

Use the actual target site's domain and HTTPS scheme. Preserve an intentional
deployment base path if the application is hosted below one. Do not use the
obsolete `/cms/mcp-task/create` route. A Codex restart or a new task may be
required after changing global MCP configuration.

## AI client bootstrap

At the beginning of work with a connected site:

1. Treat runtime `tools/list` as authoritative; optional packages and
   project providers change the available inventory.
2. Read `cms_site_context_get`, the active theme and effective component
   settings before generating site content or assuming project conventions.
3. Resolve referenced records through `*_list`, `*_get` or dedicated lookup
   tools before mutation. Pass stable numeric identifiers, not guessed names.
4. Inspect types and required properties before creating sections, content,
   companies, deals, tasks, products or documents. Ask the user when more than
   one meaningful choice remains.
5. Perform the smallest safe mutation, then read the object back and return its
   id, status, URL when available, warnings and any remaining confirmation.

Never invent a tool that is absent from `tools/list`, an identifier that was
not resolved, or a project-specific default. A local application `AGENTS.md`
may define safe defaults such as a default task executor and takes precedence
for that project.

### Going through CRM clients and personal offers

When `skeeks/cms-communication` and `skeeks/cms-proposal` are installed, an AI
client can go through companies, clients and leads and prepare personal
letters with an offer. Order of work:

1. Resolve the mailing topic (`cms_comm_topic_list`) and the offer
   (`cms_proposal_library_get`: shared Презентации and КП templates).
2. Select candidates with `cms_crm_client_overview_list` (sphere, last
   contact, former cooperation); read `cms_crm_history_get`,
   `cms_comm_message_*` and `cms_proposal_list` only for the shortlist.
3. Report candidates, reasons and draft texts to the person; continue only
   with the clients they approve.
4. Call `cms_comm_draft_create` (default: drafts in the responsible
   employee's "Черновики") or `cms_comm_campaign_create` +
   `cms_comm_campaign_recipient_add` without `confirm`. Each row returns
   `ready` or `refused` with `reason` and `message` (opted out, written to or
   offered within 30 days, already waiting in a draft or campaign, limit).
5. After the person agrees, repeat with `confirm=true` and report draft ids
   and owners or the campaign URL.
6. Sending through the API (only when the person explicitly orders a send of
   that letter): the draft is the user's own (`cms_comm_account_id`) or of
   an employee he manages by departments (an administrator: any employee);
   find it with `cms_comm_draft_list` (`cms_user_id`), hand it over with
   `cms_comm_draft_transfer` (dry run without `confirm`). A draft of an
   employee is checked and sent as his: his mailbox, signature, clients and
   day limit; the letter records who actually sent it ("по поручению").
   Anyone else's draft is refused by every draft tool alike: `success=false`,
   `reason` `not_own` (or `not_found`). `cms_comm_draft_check` (no side effects, preview
   with a dead button, `check_token`) → show the person → 
   `cms_comm_draft_send` with `check_token`, a new `idempotency_key` and
   `confirm=true`. On a timeout never resend blindly: read
   `cms_comm_send_status` by the key. `sent` means accepted by the outgoing
   server, not delivered; `unknown` is never resent.
7. Every draft states `purpose`: `advertising` (needs `cms_comm_topic_id`,
   goes with "Отписаться"), `personal` (the client wrote recently) or
   `service` (an active deal or a paid bill); personal and service take no
   topic. Never call an offer personal to skip the opt-out. Files: upload
   with `cms_storage_file_upload`, pass the id in `items[].attachments`
   (`{cms_storage_file_id, inline}`; `{Картинка}` marks the place of an
   inline picture) or `cms_comm_draft_attachment_add/remove`; read the draft
   with `cms_comm_draft_get`, change it with `cms_comm_draft_update` and check
   again. `test_mode=true` works only for the site's test pairs
   (`communication.aiTestRecipients`) and administrators, and skips only the
   "recently written / offered" checks.
8. A first offer to one chosen person (own subject and text, a presentation,
   a screenshot) is `purpose: "individual_offer"`, chosen explicitly: it
   needs `cms_comm_topic_id` (kept only for the opt-out checks) and `offer`,
   carries no "Отписаться" line or List-Unsubscribe, and every opt-out,
   complaint, bounce and repetition still blocks it. Never for campaigns.
   Do not write a signature: drafts get the sender's mailbox signature from
   the CRM once (`cms_comm_account_list` → `signature_html`); the check
   shows it (`signature`) and the opt-out (`unsubscribe`).

No tool launches a campaign. Everything saved or sent is marked "Подготовлено
ИИ" / "отправлено ИИ через API" with the OAuth client name by the server.
Contacts are masked unless `include_contacts=true`; personal client links are
never returned and must never be opened. Mailing topics and presentations can
be managed by API (`cms_comm_topic_create/update` — administrator only;
`cms_proposal_presentation_create/update`); a send never creates a topic.
Scopes: `cms.company.read`, `cms.activity.read`, `cms.communication.read`;
`cms.communication.write` (drafts, campaigns, topics, checks);
`cms.communication.mail_send` (sending, granted separately — preparing never
implies it); `cms.proposal.write` (presentations). `cms.communication.send`
is SMS and calls. Limits are a site setting (`communication.aiLimits`: 20 rows
per call, 100 drafts and recipients and 20 API sends per user and day, 30 days
between offers to a client).

## Values with one form

`work_time` goes through `services\WorkTime` in `AbstractCmsService::applyWritable()`, whatever record owns it: the form
of the administration, the theme and the blocks. A JSON string of the same list is accepted as before. Do not add a
second parser to a service. Lists of common directories (brands, collections, sections) say what belongs to this site
(`is_shown_on_site`, `is_this_site`), and never call the rest foreign: a new brand has no products yet.

## Tool catalog versioning and client cache

The tool catalog is self-describing and versioned at three levels:

- `api_version` is the stable REST/MCP contract version;
- `server_version` is the installed `skeeks/cms-mcp` implementation version;
- `tools_revision` is a SHA-256 digest of the exact schemas, scopes and tools
  authorized for the current OAuth user.

Do not use `server_version` alone as a cache key. Optional providers, project
extensions, OAuth scopes and CMS RBAC can change the authorized catalog without
changing the package release. REST `/tools` responses use a private ETag based
on `tools_revision`; clients should persist the catalog outside the chat and
revalidate with `If-None-Match`. A `304 Not Modified` response means the cached
schemas remain authoritative. Never share a catalog cache between OAuth
credential stores or users.

REST discovery supports:

- `GET /cms/rest-api/tools` for full schemas, with `prefix`, `names` and `q`
  server-side filters;
- `GET /cms/rest-api/tools/index` for a compact name/description/scope index;
- `GET /cms/rest-api/tools/{tool_name}` for one authorized schema.

MCP `initialize` and `tools/list` expose the same authorized revision under
`_meta.skeeks/toolsRevision`. MCP clients may persist `tools/list` by this
revision, although they must still follow their host client's MCP lifecycle.
Agents should reuse a known cached schema instead of repeatedly reading the
entire catalog. Fetch only a family or one schema when the requested method is
not in cache.

For stable core operations, use the direct-first path. The canonical
`scripts/skeeks-api.ps1` maps compact operations such as `company.search`,
`task.mine.active`, `product.resolve`, `store-product.resolve` and
`site.context`, `site.info`, plus `form.search`, `form.schema`, `form.submissions`,
`saved-filter.search` and `saved-filter.get`,
directly to their existing tools. Do not
read `/tools`, inspect the credential store or call context before these known
operations. Fetch `tools/{name}` only after the direct call reports an unknown
tool or invalid arguments. Every REST execution response exposes
`X-Skeeks-Api-Version`, `X-Skeeks-Server-Version` and the authorized
`X-Skeeks-Tools-Revision`, so a client can detect catalog changes without a
preflight request.

The canonical Windows OAuth/REST client is
`scripts/skeeks-rest.ps1` in this package. Keep MCP/REST transport helpers here,
not in `skeeks/cms`; the CMS skill may document and invoke this installed file.
Keep the Windows scripts together. Both login and execution use
`skeeks-rest-path.ps1`. An explicit `-CredentialPath` takes precedence.
With the shared directory configured, the default is
`%USERPROFILE%\.skeeks\oauth\rest\<host>-rest-api.json`.
Existing profiles under `.codex\oauth` remain usable when the shared file
is missing. Use one canonical path for requests and token refreshes.
Project routing belongs in `.skeeks/skeeks.json` or the existing
`.codex/skeeks.json`. Store no tokens in the project.

For a site without a credential store, run
`scripts/skeeks-rest-login.ps1 -Site <domain>` once. It owns dynamic client
registration, PKCE S256, the loopback callback, browser launch and DPAPI storage;
agents must not recreate that flow with ad-hoc scripts or inspect browser cookies.

If a tool returns `requires_confirmation`, stop before the external or
duplicate-producing action, explain the exact consequence and ask the user.
Retry with the returned confirmation flag only after explicit approval.

## Invariants

- Keep tools limited to name, description, JSON Schema, OAuth scope and callback.
- Put model access, validation, transactions, serialization and business rules in `src/services`.
- Register tool groups through `McpToolProviderInterface`; implement standalone tools through `McpToolInterface`.
- Do not duplicate bearer authentication; use `skeeks/cms-oauth2-server`.
- Check both OAuth scope and CMS RBAC before executing a tool.
- Do not add delete or destructive tools unless the security policy is explicitly changed.
- Create pages and content elements as drafts. Require an explicit publish operation.
- Return stable identifiers and URLs required for verification.
- Serialize records and relations through `AbstractCmsService::recordData()`:
  it strips `$secretAttributes` (password hashes, `auth_key`, session/OAuth/push
  token hashes, SIP passwords, marketplace keys) from every record, including
  `createdBy`, managers and other related users. Do not return raw `toArray()`
  of a model that can hold such columns; extend the list when a table gains one.
- Use table-oriented names such as `cms_tree` and `cms_content_element`.
- Do not add `.idea/` to Git.

## Domain services

- `CmsSiteService`: sites, active theme and effective theme context.
- `CmsComponentSettingsService`: component discovery and effective settings, for an administrator only
  (`PERMISSION_ROLE_ADMIN_ACCESS`, the right of that section of administration, never a list of roles; an employee still
  reads the records of his own level: `_get` with his `user_id`). Every value leaves the service through
  `ComponentSettingValues`: a key or a password is told as «заполнено» / «не заполнено», in a saved record of any
  level, in effective settings, in nested arrays, in the answer after a change and in refusals. A field declared in
  `skeeks\*` is open unless its name or value looks like a key; a field declared elsewhere, and a setting of a nested
  handler (an array with `class`), is closed until something known says it is not a key. A mark sent back keeps the
  saved value (`kept_settings`), a new key is taken and never shown. A new setting of our packages whose name does
  not tell that it is a key goes to `SECRET`; an ordinary one that only looks like a key goes to `PLAIN`.
  Tests: `component-setting-values.php` (no site needed, PHP 7.4), `component-settings.php`, `component-settings-faults.php`.
- `CmsTreeService`: sections, section types, properties, drafts and publication.
- `CmsContentElementService`: content types, publications, content properties and their enum values.
- `CmsRevisionService`: pieces of texts and their history over the core `siteRevisions`.
- `tools\ChangeSetArgument`, `DraftTool`, `ChangeSetsInterface`: the argument `change_set_id` (below).
- `CmsStorageFileService`: file lookup and multipart, URL or base64 upload.
- `CmsSavedFilterService`: public SEO filter pages, exact selector resolution,
  consistency validation and duplicate-safe creation.
- `CmsSiteContactService`: site information, phones, emails, addresses, social links and domains.
- `CmsCompanyService`: companies, duplicate checks, contacts, statuses, categories and statistics.
- `CmsDealService`: deals, deal types and statistics.
- `CmsLeadService`: leads («Сделки») through the core `LeadTriage`; `cms_lead_create`
  requires a client (company or person: own, foreign by ref or new), phones and
  emails go only to a new card, never to the lead (П2г); triage without a contacts
  choice moves the request contacts to the client card. «Откуда узнали»:
  `cms_lead_referral_list`, `referral_id` / `referral_code` in create and update
  (an inactive item is refused, null clears), `referral_id` (id or `none`) in
  the list, `referral` (`auto`, `note`) in deal data; guarded by
  `CmsLead::referralReady()` for an older core. Test:
  `CRM_LEAD_REFERRALS_TEST=local php tests/crm-lead-referrals.php`.
- `CmsContractorService`: contractor details and relations.
- `CmsContractService`: CRM contracts («Договоры», `CmsContract`), their kinds and marks; the contract of a
  service lives in `CmsDealService` (see "CRM contracts").
- `CmsUserService`: users and workers without exposing authentication secrets.
- `CmsProjectService`: projects and their managers/users.
- `CmsTaskService`: task lists, day slices, create/update, ordering and statistics.
- `CmsWorkTimeService`: task work intervals, employee work intervals and time statistics.
- `CmsActivityService`: safe `cms_log` access, company timelines and OAuth-authored comments.
- `CmsCommunicationService`: calls, SMS and provider metadata without exposing credentials.
- `ShopBillService`, `ShopPaymentService`, `ShopDocumentService`, `ShopCheckService`: optional `skeeks/cms-shop` financial domains.
- `ShopPricingService`: product prices, price types, price history, VAT and measures.
- `ShopProductService`: composite `ShopCmsContentElement` + `ShopProduct` product cards, prices, barcodes, properties and publication state.
- `ShopOrderService`: orders, sales, order items, statuses and statistics.
- `ShopStoreService`: stores, warehouses, suppliers (`ShopStore.is_supplier=1`) and `ShopStoreProduct` positions.
- `ShopStoreMovementService`: inventory documents and movement rows; the only MCP path that changes stock quantity.
- `ShopCatalogReferenceService`: brands, collections and collection stickers.
- `ShopSettingsService`: settings of the shop, deliveries and ways of payment; `ShopHandlerSettings`: what of a payment or delivery service may be seen and changed.
- `Form2Service`: optional `skeeks/cms-module-form2` forms, dynamic fields,
  enum values, safe submission management and statistics.
- `CrmReadService`: the CRM read model for AI clients — client history in one
  list and the client overview (see "CRM read model").
- `AbstractCmsService`: common lookup, pagination, property and validation helpers.

`CoreToolProvider` must not query models, save records or open transactions.

## Core tools

The executable sources of truth are the providers in `src/tools`, especially
`CoreToolProvider.php`, `CrmToolProvider.php`, `ActivityToolProvider.php`,
`CommunicationToolProvider.php` and `ShopToolProvider.php`. The runtime source
of truth is MCP `tools/list`.

- Sites: `cms_site_list`, `cms_site_get`, `cms_site_context_get`.
- Sections: a new `view_file` must be a template the theme of the section's
  site has, or the call is refused (`PageTemplates`: the same search as the page —
  theme, project, package). Only a changed value is checked; a page controller of
  the project with its own `actionView` or `render` is not second-guessed. Test:
  `PAGE_TEMPLATES_TEST=local php tests/page-templates.php`.
- Pieces of texts and their history (`RevisionToolProvider`, `CmsRevisionService`; the rules are `skeeks/cms` `revision\Revisions`, an
  older core has no such tools): `cms_html_patch`, `cms_revision_list`, `cms_revision_restore` for `object` `cms_tree`,
  `cms_content_element`, `cms_theme`.
  - `cms_tree_get`, `cms_content_element_get`, `cms_theme_get`, `cms_theme_get_active` give `revisions.<field>.revision`; pass it back as
    `revision`, and a change made since is a refusal (422), not a loss. A client that has read the text always passes it. Without it a piece is still replaced in the present text under
    a lock.
  - `edits` — 1 to 50 pairs `{old, new}`, in order, all or none; each `old` exactly once in the text. A repeated call answers
    `already_applied`; to make the same insertion again pass the present `revision`.
  - `cms_revision_restore` answers `requires_confirmation` with `later_changes` when somebody else (another person, another program
    or the same person by hand) changed the text after that revision; repeat with `confirm=true` **and** the `revision` of that answer.
  - No new scopes: `requiredScope` of these tools names several (`cms.tree.write|cms.content.write|cms.theme.write`), any of them opens
    the tool, the service checks the one of the very record, and a client is shown the one its key has
    (`McpComponent::grantedScope()`). A record of another site needs its `cms_site_id`.
  - `McpComponent::execute()` tells the history that the change comes from the API and the name of the OAuth client.
  Test: `HTML_PATCH_TEST=local php tests/html-patch.php`.
- Kinds of content: `cms_content_create`, `cms_content_update` (`cms.content.write`, administrator role as «Настройки → Контент»):
  `name`, `code`, `content_type`, `is_visible`, `is_have_page`, `is_active`, `priority`, `description`, `name_one`, `name_meny`,
  `view_file`; anything else is refused. The page of a record is shown by the template named by `view_file` or by the code; when the
  theme has none, a new kind gets `view_file=default` and a warning, otherwise its pages would answer 500. `cms_content` has no
  site: the code is unique for the installation. Test: `CONTENT_CREATE_TEST=local php tests/content-create.php`.
- Themes: `cms_theme_list`, `cms_theme_get`, `cms_theme_get_active`, `cms_theme_update`, `cms_theme_activate`.
  `cms_theme_update` changes only the validated `config` of one theme and
  refuses `is_active`. `unset` (a list of keys) takes saved keys out of `config`, so
  the theme shows its own value again; `config` or `unset` is required, a key in
  both is refused. `cms_theme_activate` (`cms.theme.write`, administrator
  role as «Дизайн сайта») delegates to the core `CmsTheme::activate()`: without
  `confirm=true` it is a preview with `requires_confirmation`; it returns the
  previous, target and active theme. Settings are stored per theme and do not
  follow a switch; `copy_config` (`true` or a list of keys) copies the previous
  theme's saved keys that the new theme's config form accepts and validates,
  and reports `copied_settings` / `skipped_settings` (`not_set`,
  `not_supported`). Test: `THEME_ACTIVATE_TEST=local php tests/theme-activate.php`.
- Settings: `cms_component_settings_list`, `cms_component_settings_get`, `cms_component_settings_get_effective`, `cms_component_settings_update`.
  The update writes to the same override level as administration: the default
  site saves default settings, any other site saves its site-level record. A
  pre-existing site-level value on the default site still wins at runtime, so
  the update reports it in `warnings`.
- Tree: `cms_tree_list`, `cms_tree_get`, `cms_tree_resolve`, `cms_tree_create`, `cms_tree_update`, `cms_tree_validate`.
- Tree types: `cms_tree_type_list`, `cms_tree_type_get`, `cms_tree_type_property_list`.
- Properties of sections: `cms_tree_type_property_get`, `cms_tree_type_property_create`, `cms_tree_type_property_update`,
  `cms_tree_type_property_enum_list`, `cms_tree_type_property_enum_get`, `cms_tree_type_property_enum_create`,
  `cms_tree_type_property_enum_create_batch`, `cms_tree_type_property_enum_update`. The structure is written by the shared trait
  `services/PropertyStructure`, the same as for content properties, under `cms.tree.write` and the administrator role. A property has no
  site: it belongs to the whole installation. `tree_type_ids` are required on create and replace the bindings; the code is unique in the
  installation (the rule of the model). No delete tools: a property is switched off.
  Test: `TREE_PROPERTIES_TEST=local php tests/tree-properties.php`.
- Content: `cms_content_type_list`, `cms_content_type_get`, `cms_content_list`, `cms_content_get`, compact `cms_content_property_list` (`content_id` is optional), targeted `cms_content_property_get` and paginated `cms_content_property_enum_list`.
- Content properties: `cms_content_property_component_list`,
  `cms_content_property_create`, `cms_content_property_update`,
  `cms_content_property_enum_get`, `cms_content_property_enum_create`,
  `cms_content_property_enum_create_batch`, `cms_content_property_enum_update`.

Content property mutations follow `/cms/admin-cms-content-property`:

- only the administrator role (`CmsManager::PERMISSION_ROLE_ADMIN_ACCESS`) may
  change property structure, under the `cms.content.write` scope;
- visibility matches the administration grid: the default site sees its own
  and site-less properties, other sites only their own; a new property belongs
  to the selected (by default current) site, and `cms_site_id` is not editable;
- `component` must be a registered `cms->relatedHandlers` id; `property_type`
  and `is_multiple` come from the handler on save. `component_settings` are
  loaded into a cloned handler without its service keys (`id`, `code`, `name`,
  `property`, `activeForm`, `model`), validated and stored as `toArray()`.
  Update merges settings; a component change starts from the new defaults.
  Before every save the service resets the model's cached handler and builds
  it from the final array settings (`primePropertyHandler`): the `Serialize`
  behavior runs before `_processBeforeSave`, so a handler first built during
  save sees a string and falls back to defaults (a `selectMulti` list would
  get `is_multiple=0`, and any update would reset it);
- `content_ids` is required on create (`cmsContents` rule) and, like
  `tree_ids`, replaces the junction rows through `RelationalBehavior` when
  present. Trees must belong to the property's site;
- a list property that has enum values cannot switch to a non-list component;
  one `is_sticker` property per site (unique index) is pre-checked; brand and
  country flags (`is_vendor*`, `is_country`) stay read-only, as in administration;
- enum create is idempotent by `value` (database collation, case-insensitive);
  a missing code is generated with `random_bytes` because the model default
  repeats within one second; codes are unique per property; `cms_image_id`
  accepts only an existing storage file id.

`CONTENT_PROPERTIES_TEST=local php tests/content-properties.php` exercises the
real callbacks against a local site and rolls back every change.
- Elements: `cms_content_element_list`, `cms_content_element_get`, `cms_content_element_create`, `cms_content_element_update`, `cms_content_element_validate`.
- Element joins: `cms_content_element_join_get`, `cms_content_element_join`,
  `cms_content_element_join_detach`.

Required properties (`services/RecordProperties`, records and sections only):

- creating without them is refused by one answer: codes, names and what to pass; the type of a new section is taken from its parent, as on saving;
- an update answers only for the properties it passes: another empty required one of an old record does not stop it, clearing a required one does;
- the check runs before the record itself is saved, and `*_validate` uses the same method, so both say the same;
- a switched-off property is not required; a property of selected sections is required only there;
- `ShopProductService` keeps `AbstractCmsService::saveProperties()`: a product saved without `properties` is not stopped by a new required property.
  With `properties` all required ones are still checked, as before.

A kind of property from another package may have two optional methods in its handler: `fromApi($value)` reads the value
(`UserException` — why it does not fit) and `getApiHint(): string` says what to pass. The hint is answered as `value_hint`.
There is no interface on purpose: the handler is loaded without this package too.
Test: `REQUIRED_PROPERTIES_TEST=local php tests/required-properties.php`.

Element joins are the administration «Связи» tab: a flat group
`cms_content_model`, referenced by `cms_content_element.cms_content_model_id`.
Every element of a group is related to every other one; storefront templates
render the group per content type (products as «Связанные товары», other
content as related records, e.g. products of a promotion). This is not the
product-variant group: variants use `shop_product.shop_product_model_id` and
`shop_product_join*`. Join tools accept up to 100 element ids of the same site.
An element that already belongs to another join group is never moved silently:
`cms_content_element_join` returns `requires_confirmation` with the conflicts,
and moves it only on `confirm=true` after the user agrees. Detach clears only
the relation, like administration «Отвязать»; a group left with one element
is removed and that element's `cms_content_model_id` is cleared. Elements are
never deleted.
- Files: `cms_storage_file_list`, `cms_storage_file_get`, `cms_storage_file_upload`.

Tree create, update and validate accept an internal section redirect through
`redirect_tree_id` with `redirect_code` 301 or 302. The target must exist on
the same site and cannot be the source section itself. Selecting an internal
target clears legacy URL, content-element and saved-filter redirect targets.
- Saved SEO filters: `cms_saved_filter_list`, `cms_saved_filter_get`,
  `cms_saved_filter_resolve`, `cms_saved_filter_create`,
  `cms_saved_filter_update`, `cms_saved_filter_validate`.

`cms_saved_filter` records are public SEO landing pages from
`/cms/admin-cms-saved-filter`, not private grid presets. A record belongs to one
site and section and must contain exactly one selector: content element,
property enum, shop brand or country. Content element and enum selectors also
require a matching `cms_content_property_id`. Resolve the section, property and
value first; upload an optional image separately; validate before writing. The
create tool is idempotent for an exact section/selector duplicate and returns
the existing record. There is no delete tool.

Every list goes through `AbstractCmsService::page()`, which adds the primary key as the last sort key (`stableOrder()`): without it the database
may repeat or lose rows between pages. A service that pages by itself must do the same. Test: `tests/list-pages.php`.

`CrmToolProvider` is the source of truth for CRM tools. It exposes table-oriented
`*_list`, `*_get`, `*_create`, `*_update` and selected `*_stats` tools for:

- `cms_site`, `cms_site_phone`, `cms_site_email`, `cms_site_address`,
  `cms_site_social`, its social-type reference and `cms_site_domain`;
- `cms_company`, its contacts, statuses and categories;
- `cms_user`, `cms_worker`, `cms_deal`, `cms_deal_type`, `cms_contractor`, `cms_project`;
- `cms_contract` (list/get/create/update, `cms_contract_action`) and `cms_contract_type_list` — only
  with a core that has contracts;
- `cms_task`, `cms_task_schedule`, `cms_user_schedule`;
- optional `shop_bill`, `shop_payment`, `shop_document`, `shop_check`.
- optional individual `shop_bill_item` and `shop_document_item` positions.

`ActivityToolProvider` exposes `cms_log` list/get/statistics, a unified
`cms_company_timeline_get`, and create/update/pin operations for comments. Only
comment records are editable; generated business history remains immutable.
Comment targets are a task (`cms_task_id`), a company or a client user. Task
comments, results and pin/edit rights follow the CMS skill's task-workflow
reference; `cms_task_comment_create` (`is_result=true`),
`cms_task_comment_list`, `cms_log_comment_pin` and the `results` block of
`cms_task_get` are thin views over those records, and serialized logs carry
`is_task_result`.

`CommunicationToolProvider` exposes calls, SMS messages and safe provider
metadata. Starting a call or sending an SMS is an external side effect and must
first return `requires_confirmation`; retry with `confirm=true` only after the
user explicitly confirms. Never serialize provider configs, SIP/ICE settings,
tokens, passwords or other credentials.

`Form2ToolProvider` is optional and returns no tools when
`skeeks/cms-module-form2` is not installed. When available it exposes:

- `form2_form` list/get/create/update, atomic `create_full` and `schema_get`;
- the installed property component catalog;
- `form2_form_property` and `form2_form_property_enum` list/get/create/update
  and full-order reorder operations;
- safe `form2_form_send` list/get/update/status/statistics operations.

There are no Form2 delete tools. Read the property component catalog before
creating fields, use enum values only with list components, and send the full
current ID sequence when reordering. Submission updates can change only status
and manager comment; processing identity comes from OAuth. Never return the
stored server, session, cookie or raw request dumps from `form2_form_send`.

## CRM contracts

`CmsContractService` exposes the contracts of `skeeks/cms` (step Д1; the code contract is the CMS
skill's `references/crm-contracts.md`): `cms_contract_type_list` (`cms.deal_reference.read`),
`cms_contract_list`, `cms_contract_get` (`cms.deal.read`), `cms_contract_create`,
`cms_contract_update`, `cms_contract_action` (`cms.deal.write`). No new scope: existing tokens work.

- The screen's path only. Records come through `CmsContractQuery::forManager()` of the OAuth
  employee and `cmsSite()`; create and update are a validated `save()` of the model; a mark is
  `contract\ContractActionForm` → `contract\ContractService`. Never write a status, a mark, the
  snapshot or a file directly, and never `updateAll`. Mark fields and `files` in create/update
  arguments are refused by name, not ignored.
- `cms_contract_action`: `sent`, `signed_our`, `signed_party`, `refusal`, `terminate`, `reopen`
  (administrator). Without `confirm` it validates the form and returns `requires_confirmation`
  with what will happen; with `confirm=true` it applies. A refusal has the text of the interface
  in both cases — «подпись обеих сторон только с подтверждением» is
  `CmsContract::SIGN_PROOF_ERROR`.
- Step Д1-15: every sending (ЭДО too) and every signature needs the file of the contract itself
  (`CmsContract::CONTRACT_FILE_ERROR`); the API attaches none, so `actionErrors()` adds where it is
  attached — in the dry run and with `confirm`. `cms_contract_get` gives `has_contract_file`;
  `cms_contract_list` has the control `no_file`.
- `sent` only records that a person has sent the contract; the CRM sends nothing (the preview
  says so). What it needs is `CmsContract::sentFileError()`, a rule of the service. Through ЭДО —
  `edo_operator` and the file of the contract, no signed copy (`SENT_EDO_ERROR` without the operator);
  `edo_external_id` is «номер или ссылка на документ», optional, up to 2000 characters. By mail and on paper — a file of the contract: without files the answer is
  `SENT_FILE_ERROR`, the only file is taken by default, of several `cms_storage_file_id` must
  name one (`SENT_FILE_CHOOSE_ERROR`); the API attaches no files, so a person attaches the file
  in the card first.
- Step Д1-14: `cms_crm_history_get` (`crm/FeedHistorySource`) reads the feed by the rule of the card —
  `crm\CrmAccess::feedReadCondition()`: a limited feed of the client and the marks of contracts only for
  contracts the employee sees; without that method (an older skeeks/cms) only an administrator gets entries.
- Step Д1-13: nothing changed here — `recordData()` still gives `document_data` through
  cms-shop's `BillContracts::documentDataFor()`, which now asks the access of the contracts stored
  as the sources of the basis (`document_data.basis_source`); that service key is dropped by
  `ShopDocument::fields()` and never reaches an answer.
- Step Д1-12: `cms_log_list`, `cms_log_get` and `cms_log_stats` read the journal through
  `CmsActivityService::journalQuery()` — `crm\CrmAccess::journalCondition()` of skeeks/cms, the
  rule of the card feeds (skill, `references/crm-access-levels.md`); without that method (an
  older skeeks/cms) only an administrator reads the journal. `cms_log_get` of an entry outside
  the rule answers as for a missing id; `cms_log_comment_update` / `cms_log_comment_pin` find
  an entry the same way, plus the employee's own comment. `logData()` gives the data of an
  entry through `entryData()`: `other_contract_id` and `addendum_id` of a contract outside
  `forManager()` are dropped — in `cms_company_timeline_get` too.
- Step Д1-11: a document serialized anywhere (its own tools, `documents` of a bill, a relation
  of a service) gives the basis stored in `document_data` through cms-shop's
  `BillContracts::documentDataFor()` — without the number and the date for an employee who does
  not see a contract of the document, with `contract_basis_hidden=true`; an update by such an
  employee does not erase the stored basis (`ShopDocumentService::keepHiddenBasis()`). `sent`
  through ЭДО needs `edo_operator` also when the contract has a file. Roles of files are never
  taken from arguments. `cms_contract_list` reads the related contracts of the page in one query.
- Step Д1-10: the state `replaced` («Заменён») in `state` of the answers and of the list filter —
  the schema enum follows `CmsContract::states()`; `replaced_end_date` is the last day because of
  the replacement, the replacer is in `replaced_by` only when the employee sees it. The action
  `unreplace` («Отменить замену») is in `CmsContractService::actions()` when the core has it and is
  refused while the replacer acts; the dry run of `reopen` warns that the replaced contract is not
  restored and that a change of the sides takes the confirmations away. `stale=true` of a file
  or a sending: made before the sides were changed, kept, not counted by `has_sign_proof`.
  A bill (`shop_bill_get`; a list does not compute it) gives `contract_basis` — `text` (the contracts the
  employee sees), `contracts`, `hidden`, `recorded`, `recorded_at` — from cms-shop's
  `BillContracts::cardBasis()`; the raw column `shop_bill.contract_basis` is never returned.
- `edo_operator` takes a code of the common list (`skeeks\cms\edo\EdoOperators`: `diadoc`, `sbis`,
  `astral`, `taxcom`, `1c-edo`) or a free text: a usual spelling is matched to its code, another
  operator is kept by its name, the bare word `other` is no operator. A sending in an answer has
  `edo_operator` (the stored value), `edo_operator_code` and `edo_operator_name`. The API never
  gets a default operator — only the windows of the card do.
- Requisites: `cms_contract_create` without `contractor_id` takes the only requisites of the side
  (several — the model asks to choose), `our_contractor_id` the default ones. `sent`,
  `signed_our` and `signed_party` are refused for a contract without the requisites of both sides
  (`CmsContract::REQUISITES_PARTY_ERROR` / `REQUISITES_OUR_ERROR`), in the dry run too. After the
  first sending a filled contractor is neither changed nor emptied; an empty one can be filled.
- `sent` with `method=edo` takes the optional `sign_our` (false by default): our signature of the
  same day is marked with the sending, in one transaction, without a signed file. With another
  method or another action it is refused (`CmsContract::SIGN_WITH_SEND_ERROR`); a contract we
  have signed already just gets the sending. Existing calls without the argument do not sign.
- `signed_our` / `signed_party` with `edo_operator` (or `edo_external_id`) set `ContractActionForm::$proof` to ЭДО:
  when the mark is the second signature and the contract has no confirmation, the service
  records a sending through ЭДО on the day of the signature in the same transaction
  (`SIGN_PROOF_EDO_ERROR` without the operator). Without a confirmation the answer is the short
  `SIGN_PROOF_WINDOW_ERROR`.
- Not exposed on purpose: `prolong` and `endRefusal` (the daily job), deleting, and file upload.
  Files are read only (`files` of `cms_contract_get`: role, name, `download_url` — the protected
  download of the contract card, which needs the employee's CRM session; the public address of
  the storage is never given, and `cms_storage_file_list` / `cms_storage_file_get` do not give
  contract files either: no list row, «not found» for a hidden contract, no address or storage
  path for a visible one). A form attaches a file by
  a token of `TemporaryUploads`, which belongs to a web session; a bearer request has none, so
  there is no ready way to attach. Until one exists the second signature passes through the API
  only when the contract already has a confirmation: a file attached by a person, or a sending
  through ЭДО with the document number (which `sent` can mark).
- Days (`start_at`, `end_at`, `date`, `ends_at`, the list borders) take «2026-12-10» or a unix
  time (an integer of at least 9 digits) and are stored as the midnight of
  `CmsContract::dayTimeZone()`; anything else — «2026-02-30», «tomorrow», another format — is
  refused; answers repeat them as
  `start_date`, `end_date`, `sent_date`… The shown state is `state` (`CmsContract::getState()`),
  the stored one is `status`.
- A related contract is named only when the employee sees it (`CmsContract::visibleParent()`,
  `visibleChildren()`, `visibleReplaces()`, `visibleReplacedBy()`). A hidden one leaves no id and
  no number in a card or a list row: `parent` / `replaces` are `{hidden: true}`, the keys
  `parent_id` / `replaces_contract_id` are removed (`is_child`, `parent_hidden`,
  `replaces_hidden` tell what is there), `children_hidden` and `replaced_by_hidden` are numbers,
  and a hidden contract is refused as a `parent_id` / `replaces_contract_id` filter. `deals` are
  `getDeals()->forManager()` with `deals_total` and `deals_hidden`. `parent_end_at` of an
  additional agreement is refused when the employee does not see the parent (the model rule).
- Tests tell a refusal from a breakage: `refused()` of `tests/contract-tools.php` accepts only
  exactly `yii\base\Exception` or a `UserException`; a PHP or database error fails the test.
- The contract of a service: `AbstractCmsService::recordData()` adds `contract_set` to every
  serialized `CmsDeal` and, when the contract is outside `forManager()`, removes `cms_contract_id`
  and sets `contract_hidden` — the key is removed, not nulled, so a client that sends a record
  back cannot unlink the contract. `cms_deal_create/update` write `cms_contract_id` through
  `$deal->save()` (`CmsDeal::validateContract()`); an id the employee does not see is refused
  before the model with one text for a hidden and a missing contract. `cms_deal_list` filters:
  `contract_control` (`CmsDealQuery::contractControl()`) and `cms_contract_id` (a visible
  contract only). What may be chosen: `cms_contract_list` with `available_for_deal_id`
  (`CmsDeal::availableContracts()`).
- An older core: without the contract classes the tools are not registered; with the classes and
  without the tables each tool answers that the migrations are not applied; without
  `cms_deal.cms_contract_id` the deal tools work as before and refuse only the contract arguments.

`CONTRACT_TOOLS_TEST=local php tests/contract-tools.php` covers the catalogue, the actions, the
access levels and the contract of a service on a local site (rolled back). The MCP part of
`skeeks/cms` `tests/crm-leak-audit.php` includes `cms_contract_get`, `cms_contract_list` and a
service under a hidden contract.

## CRM read model and package extensions

`CrmReadToolProvider` exposes `cms_crm_history_get`, `cms_crm_client_overview_get`
and `cms_crm_client_overview_list` (`CrmReadService`, classes in `src/crm`).
A client is a lead, a company or a client person (`crm\CrmRecord`), resolved
only through `forManager()` of the OAuth employee.

- The history is the card feed (`crm\FeedHistorySource`: `CmsLogQuery::activity()`
  of the record, exactly the card's entries; `tests/crm-read.php` compares
  them) plus the records of the card blocks (`crm\RecordsHistorySource`:
  tasks, deals, optional bills and payments) and package sources. It is not
  a raw `cms_log` dump: `cms_company_timeline_get` stays the change log of a
  company and its records.
- A feed type owned by a package is described by that package
  (`crm\HistoryLogDescriberInterface`, keyed by log type), with the same
  access rule as its feed renderer: `access: false` and no content when the
  employee may not see the record behind the entry.
- Events outside the feed come from `crm\HistorySourceInterface`; overview
  sections from `crm\OverviewContributorInterface` (a page of clients at once).
- Packages register providers, describers, sources, contributors and personal
  link patterns in `Yii::$app->params['cmsMcp'][<extension>]` of their own
  config (`McpComponent::extensions()`), never in a `cmsMcp` component block:
  a component config without `class` breaks sites that do not install
  cms-mcp. Keyed entries; `null` switches one off. Their classes may
  implement cms-mcp interfaces because only cms-mcp loads them.
- Pages made of something else than `description_full` come from another package: `params['cmsMcp']['pageTexts']['<name>']` is a class of
  `tools\PageTextsInterface`. It adds to the answer of `cms_tree_get`, refuses a text nobody would see before `cms_tree_create`, `cms_tree_update`
  and `cms_html_patch` save it (judged by the view the call leaves), and serves its own objects in `cms_html_patch` and `cms_revision_*`.
  The administration and `cms_revision_restore` of the text itself are not refused; the answer of the return carries `warning`.
- `change_set_id` says «only the draft». `McpComponent::execute()` checks it once for every tool, before it runs
  (`tools\ChangeSetArgument`): a tool whose schema does not name the argument refuses, so does an empty number, another spelling
  (`changeSetId`) and one put inside of another argument. Never skip this check for a tool and never add the argument to a schema of a
  tool that does not honour it. The change sets come from another package: `params['cmsMcp']['changeSets']['<name>']` is a class of
  `tools\ChangeSetsInterface`; its `draftTools()` adds arguments to tools of this package (`DraftTool`) and its `execute()` runs instead
  of them when the number is given. Without such a package no schema has the argument.
  `cms_html_patch`, `cms_tree_update`, `cms_content_element_update` and `cms_theme_update` answer `state`: `published` or `draft`.
  Scopes `cms.view.read`, `cms.view.write` and `cms.view.script` (scripts: of a template, of the whole site, new ones in drafts of texts) belong to `skeeks/cms-site-blocks`. Test: `CHANGE_SET_TEST=local php tests/change-set-argument.php`.
- Action tools of packages that mark what an AI client prepared read the
  client from the OAuth token of the running tool:
  `McpComponent::getCurrentAccessToken()` / `getCurrentClientName()` (set
  only inside `execute()`), never from arguments. `execute()` logs
  `oauth_client_id` with every tool call. Such tools save only with
  `confirm=true`; without it they return `requires_confirmation` and what
  would be done (skeeks/cms-communication `CommunicationActionToolProvider`).
- Personal data: every text and contact of these tools goes through
  `crm\CrmReadContext` (`text()`, `email()`, `phone()`): masked unless
  `include_contacts=true`. Personal links of a client (`personalLinkPatterns`:
  sending pages, opt-out links) are always replaced — opening one counts as
  the client's opening or opt-out. Never return sending codes.
- Dates are ISO 8601 in the formatter time zone (`crm\CrmDate`).
- Last contact = the newest call or message (letter, SMS) of the record's feed
  and, for a company or client person, of its leads; the list filters it with
  separate indexed subqueries (`lastContactSql()`), never one OR subquery.

`CRM_READ_TEST=local php tests/crm-read.php` checks the feed equality for real
clients, pagination, filters, masking and worker visibility in a read-only
transaction through `McpComponent::executeTool()`.

`ShopToolProvider` exposes product, sales and inventory tools for:

- `shop_product` together with its `ShopCmsContentElement` card;
- joined product-model groups through `shop_product_join_get` and
  `shop_product_join`; distinct existing groups are never merged automatically;
- `shop_product_price`, `shop_type_price`, read-only price history,
  `shop_vat` and `cms_measure`;
- `shop_order`, `shop_order_item`, `shop_order_status`;
- `shop_store`, suppliers through `shop_store_supplier`, and `shop_store_product`;
- `shop_store_doc_move` and `shop_store_product_move` rows; movement rows can
  only be created or edited while their document is not approved;
- `shop_brand`, `shop_collection`, `shop_collection_sticker`.

`shop_settings_get` and `shop_settings_update` (`ShopSettingsService`) are «Настройки магазина», «Способы доставки» and
«Способы оплаты» of administration: the same models, the same administrator role, the site of the request only.

- One tool reads, one writes. A new setting is a line of `ShopSettingsService::SETTINGS`: the schema, the explanation, the
  check and the answer come from it. Do not add a tool per entity.
- Keys never pass the API. `ShopHandlerSettings` opens a field of a handler only when it is known not to be a key: yes/no, a
  choice from a list, or a name of `OPEN`. A field of an unknown package is closed until it is listed; addresses of gateways
  are closed as well, another address would receive the keys. Never return `component_config`: the form of a delivery stores
  the whole record inside it, nested settings and keys included.
- Settings are merged into the stored ones, never replaced; a handler of a record with keys is not changed.
- A refusal is a `UserException` that names the field and never the passed value: refusals are logged, and there are
  addresses of people among the settings. Anything else is caught by `guarded()`: the text of a database error carries the
  row, only its class and place are logged.
- All in one transaction that starts with the lock of the `cms_site` row (a new site has no `shop_site` row yet). A dry run goes the same way and rolls back.
  The cache of settings is dropped after the end of the transaction, not only by the models inside it.
- Only the passed attributes are validated and written: an old value that would not pass today does not block the rest.

Test: `SHOP_SETTINGS_TEST=local php tests/shop-settings.php`; `tests/shop-settings-faults.php` breaks every rule on purpose.

Never mutate `shop_store_product.quantity` directly. Use
`shop_store_doc_move_create_full`, then explicitly approve the document. Product
cards are drafts unless `publish=true`. Resolve `cms_content`, tree, brand,
collection, measure and product type first; ask the user when the choice is
ambiguous.

For imports and exact lookups, never page through a whole product catalog or
store. Use `shop_product_resolve` with `id`, `code`, `brand_sku` or `barcode`,
and `shop_store_product_resolve` with `shop_store_id` plus `shop_product_id` or
`external_id`. Use the domain-specific `shop_product_upsert` and
`shop_store_product_upsert` tools for idempotent writes. Their batch variants
accept at most 20 products and 50 store positions and return an independent
result per row. Upload files separately under `cms.storage.write`, then pass
their ids to product upsert; do not bypass OAuth scope separation in a
cross-domain composite tool.

Price mutations use `ShopProductPrice` business behavior and add an explicit
`shop_product_price_change` audit record. Existing bill and document positions
must be changed one at a time through their item tools; do not replace the full
items array on update because the underlying models rebuild all rows.

There are no delete tools. Company creation should call
`cms_company_duplicate_check` first or use `cms_company_create_full`, which
returns `requires_confirmation` when possible duplicates exist. In that case
the client must ask the user before retrying with `allow_duplicate=true`.

All mutations run under the CMS identity established from the OAuth access
token. Never accept `created_by` or `updated_by` from MCP arguments. A task may
name a different `executor_id`, but its creator remains the OAuth user.

Bearer authentication is stateless: establish the CMS identity with
`Yii::$app->user->setIdentity()` and never call `login()`, start a PHP session
or regenerate a session id from the MCP controller.

For `/cms/admin-cms-site-info`, use `cms_site_info_get` and `cms_site_update`.
The editable fields are `name`, `image_id`, `favicon_storage_file_id` and
`work_time`; upload logo/favicon through storage first. `favicon_note` in the
answer means the folder of the site has its own `favicon.ico`, and `/favicon.ico`
shows that file, not the uploaded icon: tell the user, the API does not delete it. Site-contact and domain
lists default to the current site, and get/update cannot cross to another site
unless that site is explicitly selected. Domain creation and update validate a
bare hostname; `is_main=true` demotes the previous main domain. Use
`cms_site_social_type_list` before creating social links. There are no delete
tools for site contacts or domains.

## API observability

MCP and REST requests use structured Yii logging through `ApiLogService`.
Keep these categories stable so applications can route them independently:

- `skeeks.cms.api.rest`: REST request, authentication, tool and response timing;
- `skeeks.cms.api.mcp`: MCP request, JSON-RPC, authentication, tool and response timing;
- `skeeks.cms.api.task`: detailed `cms_task_list` count, fetch and serialization phases.

Start events for requests, tools and task-list phases are flushed immediately,
so the last persisted event identifies the phase in which a terminated request
was waiting. Every request has an `X-Request-ID` response header and the same id
in all related log records. Never log bearer headers, access or refresh tokens,
client secrets, cookies, passwords, raw request bodies, uploaded data, full
descriptions or arbitrary search text. Log only safe argument summaries,
durations, counts, memory, user ids and redacted exceptions.

Applications enable file collection with Yii `FileTarget` entries for these
categories. Transport-independent business logic remains free of project log
paths; project configuration owns filenames, rotation and retention.

For task reads, `q` searches the task name and description only. Resolve a
worker first and use `created_by` for the author, `executor_id` for the
executor, and combine either with named filters such as `mine`, `active` and
`overdue`. Task list responses include shallow user/project/company references;
never serialize authentication fields from related `cms_user` records.

For ambiguous status, category, deal type, executor or duplicate choices,
return available reference records and let the client ask the user instead of
guessing.

For company reads, use `cms_company_status_id`, `company_type`,
`cms_company_category_id`, `manager_id`, `created_by` and the `created_at`
date range instead of downloading all companies. These filters accept a single
identifier/value or an array where the schema allows it. Company list sorting
supports `id`, `created_at`, `name`, `status` and `type`; named filters cover
tasks, the current user's tasks, overdue deals, unpaid bills and overdue bills.
`cms_company_update` replaces category and manager junction-table relations
when `category_ids` or `manager_ids` is present; an empty array explicitly
clears that relation, while an omitted field leaves it unchanged.
For category migrations, prefer `cms_company_category_replace`: it changes
only `from_category_id` to `to_category_id`, preserves every other category,
accepts at most 100 authorized companies and returns compact before/after ID
arrays. Company user and manager relations must always be serialized as safe
references, never as raw `cms_user` records.
For ordinary company-name lookup, set `search_scope=name`; use
`search_scope=all` only when contacts, addresses, contractors or related users
must participate in the search.

## Content creation workflow

1. Read the site, active theme and component settings.
2. Resolve the parent section and inspect available section/content types.
3. Inspect required properties; ask the user when a meaningful type choice is ambiguous.
4. Generate images on the client and upload them through `cms_storage_file_upload`.
5. Create the page or publication as a draft with HTML containing returned file URLs.
6. Validate the record and additional properties.
7. Publish explicitly and return its URL for client-side browser verification.

Image generation and browser automation are client capabilities. MCP provides
storage upload, CMS mutations and verification URLs.

## Common operating workflows

- Company with follow-up tasks: resolve statuses, categories and workers;
  check duplicates; create the company and contacts; create tasks using the
  returned company id; read the company timeline for verification.
- Article or news item: resolve content type and parent tree section; inspect
  properties; upload generated assets; create a draft; validate; publish
  explicitly; return and optionally open the resulting URL.
- Product: resolve content/tree, measure, product type, brand, collection and
  price type; create the product card as a draft; add prices and images;
  validate and publish explicitly.
- Financial analysis: use filtered `*_list` and `*_stats` tools for bills,
  payments, documents and checks. Change bill/document rows only through their
  item tools and read totals back after each mutation.

`shop_payment_list` and `shop_payment_stats` accept `available_for_user_id`
(top-level or inside `filters`) under the existing `cms.finance.read` scope.
Resolve the worker with `cms_worker_list` first. Only an administrator may
select another worker; a worker may select self. The selected employee's
company/client visibility is intersected with the OAuth viewer's scope,
never substituted for it. Invalid/non-worker IDs fail; `shop_payment_get`
still resolves the payment through the viewer's ordinary manager scope.
List and statistics share all payment query filters and created_at date ranges;
a date-only date_to includes the end of that day. Test the real tool callbacks
and administration predicates with `PAYMENT_VISIBILITY_TEST=local php
tests/payment-visibility.php` against a local site (read-only transaction;
default local identities 1 and 110, September 2026 payments).
- Inventory: create movement rows inside an unapproved movement document;
  present the consequence; approve explicitly to change stock.

Prefer server-side filters, named filters, date ranges, pagination and
statistics over downloading full tables. Preserve ids from one step and reuse
them in later mutations.

## Project extensions

Keep project-only MCP classes in the application, for example under
`common/mcp`. Register providers through `cmsMcp.toolProviders`:

```php
'components' => [
    'cmsMcp' => [
        'toolProviders' => [
            \skeeks\cms\mcp\tools\CoreToolProvider::class,
            \common\mcp\ProjectToolProvider::class,
        ],
    ],
],
```

Use project services for business logic. To replace a core service while
retaining its tool contracts, configure `CoreToolProvider`:

```php
'toolProviders' => [
    [
        'class' => \skeeks\cms\mcp\tools\CoreToolProvider::class,
        'treeServiceConfig' => \common\mcp\services\ProjectTreeService::class,
    ],
],
```

Core replacement properties: `siteServiceConfig`, `settingsServiceConfig`,
`treeServiceConfig`, `contentServiceConfig` and `storageServiceConfig`.
CRM replacement properties live on `CrmToolProvider`, including
`companyServiceConfig`, `dealServiceConfig`, `contractServiceConfig`, `contractorServiceConfig`,
`userServiceConfig`, `projectServiceConfig`, `siteContactServiceConfig`,
`taskServiceConfig`, `workTimeServiceConfig` and the optional shop service
configs. Map project permissions through `cmsMcp.toolPermissions`.
Shop replacement properties live on `ShopToolProvider`: `productServiceConfig`,
`orderServiceConfig`, `pricingServiceConfig`, `storeServiceConfig`, `movementServiceConfig` and
`referenceServiceConfig`. Map project permissions through `cmsMcp.toolPermissions`.
Activity and communication replacement properties are `activityServiceConfig`
on `ActivityToolProvider` and `communicationServiceConfig` on
`CommunicationToolProvider`.
Form2 replacement uses `serviceConfig` on `Form2ToolProvider`.
Saved-filter replacement uses `serviceConfig` on `SavedFilterToolProvider`.
Register new OAuth scopes on the MCP resource.

When the package adds scopes, existing access tokens intentionally keep their
original scope snapshot. OAuth clients registered without an explicit scope
allow-list can reuse the same `client_id`, but the MCP client must run the
authorization flow again to receive a token containing the new scopes. Clients
registered with an explicit scope list remain restricted to that list.

## Verification

- Confirm every callback exists and every required scope is registered in `src/config/common.php`.
- Confirm no delete tools were introduced.
- Validate Composer JSON and PHP syntax when a PHP runtime is available.
- Use `ast-index` before raw search for SkeekS vendor symbols.

## Task actions and work time

Use `cms_task_action` with `id` and one action: `accept`, `start`, `pause`,
`complete`, `approve`, `reopen`, `cancel`. `start` also resumes paused work.
`complete` marks a self-assigned task ready, otherwise submits it for author
review. `approve` belongs to the author. `pause` and completion close the task
interval but leave the employee working day running, matching administration.
The OAuth identity is the actor; an administrator cannot start another
employee's timer through this API.

`cms_task_create` and `cms_task_update` reject `status` at both top level and
inside `attributes`. Do not use raw schedule CRUD to emulate task actions.
Task lifecycle orchestration belongs to `skeeks/cms/services/TaskWorkflow`,
shared with the administration widget; the MCP service resolves record access
and serializes only safe interval fields. Task actions use `cms.task.write`;
interval changes are inherent side effects of this task operation.

`cms_task_status_repair` is an administrator-only recovery of an unknown
status. It follows the exact audit chain to an accepted/paused state, refuses
open intervals and missing history, and records recovery using normal model
events. It never changes a valid status or creates work-time history.

Run `TASK_WORKFLOW_TEST=local php tests/task-workflow.php` only against a local
site (`TEST_APP_ROOT`, default `/app`). Tests use real model validations and
transactions, and roll back all database changes. Test users 1 and 23 must exist.
`TASK_COMMENTS_TEST=local php tests/task-comments.php` covers task comments,
results, pinning and comment edit rights under the same local-only rules.
## Explicit HTTP test-site authorization

The Windows login, REST and direct-first clients accept `-AllowInsecureHttp`
only as an explicit per-invocation opt-in for a user-approved HTTP test site.
HTTPS remains the default. Login takes `-Site http://<host>`; REST and
`skeeks-api.ps1` take the plain host and reuse the stored resource URL.
Pass the switch on subsequent HTTP reads, writes and token refreshes too.
OAuth metadata endpoints remain bound to the selected host and port; the
REST HTTP exception is bound to `-Site`. PKCE, state verification, loopback
callback and DPAPI storage still use the canonical implementation.
