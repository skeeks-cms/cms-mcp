# SkeekS CMS MCP

Extensible MCP server at `/cms/mcp` for sites, themes, settings, pages,
content elements, storage files, public SEO landing filters and CRM tasks. Destructive tools are deliberately
not provided.

When `skeeks/cms-module-form2` is installed, the same API can create and edit
dynamic forms, fields and list options, read complete form schemas, reorder
fields, process submissions and aggregate submission statistics. The provider
is optional and contributes no tools on projects without Form2.

The same tool registry is available through a REST adapter under
`/cms/rest-api`. It uses its own OAuth protected resource, checks the same
scopes and CMS RBAC permissions as MCP, and exposes only tools available to the
authorized user:

```text
GET  /cms/rest-api                  API metadata
GET  /cms/rest-api/tools            available tools and JSON Schemas
GET  /cms/rest-api/tools/index      compact authorized tool inventory
GET  /cms/rest-api/tools/{name}     one authorized tool schema
GET  /cms/rest-api/context          cms_site_context_get shortcut
GET  /cms/rest-api/openapi          generated OpenAPI 3.0 document
POST /cms/rest-api/tools/{tool_name} execute a tool with its arguments as JSON
```

Example:

```bash
curl -X POST https://example.com/cms/rest-api/tools/cms_site_get \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"id":1}'
```

REST is a transport adapter rather than a second implementation: MCP and REST
both execute the same registered tools, domain services, OAuth scope checks and
CMS permissions. Access tokens remain managed by `skeeks/cms-oauth2-server`.

On Windows, authorize a site once with the packaged OAuth client and then use
the REST client for discovery and execution:

```powershell
& "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File '.\scripts\skeeks-rest-login.ps1' -Site 'example.com'
& "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File '.\scripts\skeeks-rest.ps1' -Site 'example.com' -Action tools-index
```

The login client performs metadata discovery, dynamic client registration,
PKCE S256, loopback callback handling and DPAPI credential storage. It opens
the user's default browser and never prints tokens or client secrets. The REST
client rotates refresh tokens and caches the authorized tool catalog by ETag
and `tools_revision`. Network requests time out after 120 seconds by default;
use `-RequestTimeoutSeconds <seconds>` to change the limit or `0` to disable it.

For common AI workflows, call the intent-oriented fast client directly. It
uses the nearest project profile (`.skeeks/skeeks.json`, with
`.codex/skeeks.json` as a fallback in the same directory) and does not
download the tool catalog before known operations:

```powershell
& "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File '.\scripts\skeeks-api.ps1' -Operation company.search -Query 'SkeekS'
& "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File '.\scripts\skeeks-api.ps1' -Operation task.mine.active -Limit 20
& "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File '.\scripts\skeeks-api.ps1' -Site 'example.com' -Operation product.resolve -Code 'sku-100'
& "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File '.\scripts\skeeks-api.ps1' -Site 'example.com' -Operation store-product.resolve -StoreId 1 -ProductId 100
& "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -ExecutionPolicy Bypass -File '.\scripts\skeeks-api.ps1' -Site 'example.com' -Operation form.search -Query 'Обратная связь'
```

If a direct call fails because a tool or argument changed, the client reads
only that tool schema as a fallback. `skeeks-rest.ps1` remains the lower-level
client for all other tools. List operations are compact by default; pass
`-Full` only when the complete records are required.

Bulk catalog clients should use exact, idempotent tools instead of repeatedly
paging list endpoints: `shop_product_resolve`, `shop_product_upsert`,
`shop_product_batch_upsert`, `shop_store_product_resolve`,
`shop_store_product_upsert` and `shop_store_product_batch_upsert`. Storage
uploads remain a separate operation and scope. Content property discovery is
compact and paginated; fetch one heavy component configuration through
`cms_content_property_get` and enum values through
`cms_content_property_enum_list`.

Content properties (administration «Характеристики», `cms_content_property`)
can be created and edited by an administrator. Read
`cms_content_property_component_list` first, look for an existing property with
`cms_content_property_list` (`q`; without `content_id` — all fields of the site), then call `cms_content_property_create` with
`name`, `component` and `content_ids` (plus `code`, `component_settings`,
`tree_ids`, shop flags `is_offer_property`, `is_img_offer_property`,
`is_sticker`). The component determines `property_type` (S, N, B, L, E, T, A;
other packages add their own letters, for example V and C for a shop brand and
collection, and explain the value in `value_hint`)
and multiplicity; settings are validated by the component and stored as its
`toArray()`, exactly as administration does. `cms_content_property_update` is
partial; `content_ids`/`tree_ids` replace bindings when present. List variants
use `cms_content_property_enum_get`, `cms_content_property_enum_create`
(idempotent by value), `cms_content_property_enum_create_batch` (up to 100,
per-row result) and `cms_content_property_enum_update`. There are no delete
tools. Run `CONTENT_PROPERTIES_TEST=local php tests/content-properties.php`
against a local site only; all changes are rolled back.

Properties of sections (administration «Типы разделов → Свойства») are written the same way: `cms_tree_type_property_create` with `name`,
`component` and `tree_type_ids`, `cms_tree_type_property_update`, and list variants through `cms_tree_type_property_enum_*`. They have no
site: a property belongs to the whole installation. For example, a short name for menus is a text property `short_name`; its value is set by
`cms_tree_update` in `properties`.

`cms_saved_filter_*` manages the public SEO landing pages shown in
`/cms/admin-cms-saved-filter`; these are not personal admin-grid presets. Each
record belongs to a site and section and uses exactly one selector: a content
element, a property enum value, a shop brand or a country. The service validates
the selector and its property, prevents exact duplicates, exposes the public
URL, and supports list/get/resolve/create/update/validate without deletion.

Site identity and contacts use table-oriented tools. `cms_site_info_get` and
`cms_site_update` read or change the current site's name, logo, favicon and
work schedule; upload images through `cms_storage_file_upload` first.
`cms_site_phone_*`, `cms_site_email_*`, `cms_site_address_*`,
`cms_site_social_*` and `cms_site_domain_*` provide list/get/create/update
operations scoped to the selected site. Use `cms_site_social_type_list` before
choosing a social type. Setting `is_main` on a domain makes it the site's main
domain. No contact or domain delete tools are exposed: `is_active: false` hides a
phone, an email, an address or a social link from visitors everywhere, lists show
both (`is_active` filters). An address needs no coordinates; give both or none.

For dynamic forms, first call `form2_form_property_component_list`, then either
assemble the form incrementally or use `form2_form_create_full` to create the
form, fields and enum options atomically. Read the result through
`form2_form_schema_get`. Submission tools deliberately omit saved server,
session, cookie and raw request dumps; updates are limited to status and the
manager comment.

### Settings of a shop, deliveries and payments

Two tools of `skeeks/cms-shop`, for the administrator only:

- `shop_settings_get` (`cms.shop.settings.read`) — the settings of the shop («Настройки магазина»), its ways of
  payment and deliveries, what every field means, the installed payment and delivery services, and `warnings`: what
  keeps a buyer from placing an order;
- `shop_settings_update` (`cms.shop.settings.write`) — changes any of them in one call. Everything passed is saved, or
  nothing is. `dry_run: true` answers the same and saves nothing.

A typical shop — pick-up and a courier, payment on receipt:

```json
{
  "settings": {"order_required_fields": ["phone", "first_name"], "notify_emails": ["orders@example.com"]},
  "pay_systems": [{"name": "Оплата при получении", "description": "Наличными или картой"}],
  "deliveries": [
    {"name": "Самовывоз", "handler": "pickup"},
    {"name": "Курьер", "handler": "simple", "price": 300, "free_price_from": 5000, "pay_systems": ["Оплата при получении"]}
  ]
}
```

Two things of the shop have tools of their own: a pick-up point is a store with an address (`shop_store_create`), and
prices need a default price type (`shop_type_price_create`, `is_default: true`). `warnings` says when either is missing.

A record without `id` is created, with `id` — changed; only the passed fields change. A second record with the same name
is refused, so a repeated call makes no twins. There is no deletion: `is_active: false` hides a record.

Keys and passwords of payment and delivery services are never accepted and never returned: the answer says «заполнено»
or «не заполнено» and gives `admin_url`, where an employee types them in. A service that lacks its keys is created with
`is_active: false` and switched on after that.

A key issued before these tools does not have the two scopes: the tools are absent from its list, a direct call is
refused with `Missing OAuth scope`. Authorize the site again to get them (`skeeks-rest-login.ps1`).

Working hours (`work_time` of the site, its address and a store) have one form everywhere, described in the schemas;
anything else is refused with an example. Fields of a store are named in its schema, `is_*` accept `true` and `false`.
A pick-up delivery without an active store that has an address gives a warning.

Order of work for a whole shop, from reading the site to one publication:
[docs/shop-by-api.md](https://github.com/skeeks-cms/cms-site-blocks/blob/main/docs/shop-by-api.md) of
`skeeks/cms-site-blocks`; the site returns it by `cms_view_source_get` with `source=guide`.

The collections mode belongs to a section of the catalog: `cms_tree_update` with `attributes`
`shop_has_collections` and `shop_show_collections`.

### Brands, collections and sections of several sites

Brands and collections are one directory for all sites of an installation. `shop_brand_list` and `shop_collection_list`
return all of it, so a record that exists is not created twice. What belongs to this site is marked
`is_shown_on_site` and comes first, `shown_products_count` is the number of its products this site shows now, and
`site` tells how many records are others. `shown_on_site: true` leaves only those of this site. It needs
`skeeks/cms-shop` 3.2.7.64 or later; with an older one the answer is as before.

`cms_tree_list` without `cms_site_id` returns sections of all sites: each has `is_this_site`, and `site` tells how many
are foreign.

The texts and pictures of a brand or a collection are written at once and are not a part of a change set.

### CRM contracts

With a `skeeks/cms` that has the «Договоры» section, the CRM tools include contracts of
companies and client persons, through the employee's `forManager()` scope:

- `cms_contract_type_list` (`cms.deal_reference.read`) — the kinds and their defaults;
- `cms_contract_list`, `cms_contract_get` (`cms.deal.read`) — filters by client, kind, shown
  state, signatures, control lists and term; the card with files (a protected download link), sendings, appendices
  and agreements, services and the actions allowed now;
- `cms_contract_create`, `cms_contract_update` (`cms.deal.write`) — the fields of the form;
- `cms_contract_action` (`cms.deal.write`) — `sent`, `signed_our`, `signed_party`, `refusal`,
  `terminate`, `reopen`: without `confirm` a check and a description of the consequence, with
  `confirm=true` the mark. The second signature needs a confirmation that is already with the
  contract (a signed copy or a scan attached in the section, or a sending through ЭДО that
  names the operator). `sent` is a record that a person has sent the contract (nothing is sent by
  the CRM). Through ЭДО the operator is enough (`edo_external_id` — the
  number of the document or a link to it — is optional); by mail and on paper
  it needs a file of the contract: the only one is taken, of several `cms_storage_file_id`
  names one. `edo_operator` is a code of the common list (`diadoc`, `sbis`, `astral`, `taxcom`,
  `1c-edo`) or the name of another operator; usual spellings are matched to a code, the answer
  gives `edo_operator_code` and `edo_operator_name`. `sign_our=true` with a sending through ЭДО marks our signature too (off by
  default). A second signature may name the ЭДО document itself (`edo_operator`,
  optionally `edo_external_id`): the sending through ЭДО is recorded with it. `unreplace` takes the mark
  «заменён» away from a contract whose replacer was returned to work or no longer points at it.

A contract replaced by another one has the state `replaced` from the day the new one starts
(`replaced_end_date` is its last day); until the new contract becomes active the old one acts as
before. A contract in a refusal acts until its last day inclusive. `stale=true` of a file or a
sending means it was made before the sides of the contract were changed: it is kept and does not
confirm the signatures. `shop_bill_get` returns `contract_basis`: the basis «Договор №… от …» written
into the bill when it was issued (`recorded`), as the employee may see it (`text`, `hidden`).

Files are read only, there is no delete, and automatic prolongation stays with the system.
`cms_deal_*` read and write `cms_contract_id` — the contract a service is provided under;
`cms_deal_list` filters by `contract_control` and `cms_contract_id`. A contract the employee
does not see is never named: the service says only `contract_set` and `contract_hidden`.

### Reading a CRM client (AI clients)

Three read tools give an AI client the whole picture of a lead, a company or
a client person, through the employee's `forManager()` scope:

- `cms_crm_history_get` (`cms.activity.read`) — the history in one list,
  newest first: the card feed (calls, comments, letters and SMS, proposal
  events — the same entries as the card) plus the records of the card
  blocks (tasks, deals, bills, payments) and package events (opt-outs).
  Every entry has `date`, `type`, `subtype`, `title`, `summary`,
  `direction`, `channel`, `actor` (employee, client, system) and `ref` — the
  tool that opens the record. Filters: `types`, `date_from`/`date_to`;
  `include_related=true` adds the feeds of a company's leads and deals.
- `cms_crm_client_overview_get` and `cms_crm_client_overview_list`
  (`cms.company.read`) — one call per client for going through the base:
  status, sphere (company categories), responsible, the client's sites, last
  contact and its channel, cooperation (deals, paid bills, payments, when it
  ended), open tasks, package sections (`proposals`, `mailing`). The list
  filters `no_contact_days`, `had_payments`, `no_active_deals`,
  `category_ids` and others, 50 clients per page.

Contacts are masked by default (`i***@domain.ru`, `***-**-67`, `[телефон]`
in texts): the data may go to an external model. `include_contacts=true`
returns them in full. Personal links of a client (a sending page, an opt-out
link) are always replaced with `[личная ссылка клиента]`: opening one would
count as the client's action.

Optional packages extend the API without depending on this package, through
`Yii::$app->params['cmsMcp']` in their own config (inert when cms-mcp is not
installed):

```php
'params' => ['cmsMcp' => [
    'toolProviders' => ['communication' => CommunicationReadToolProvider::class],
    'historyLogDescribers' => ['message' => MessageHistoryDescriber::class], // crm\HistoryLogDescriberInterface
    'historySources' => ['mailing' => MailingHistorySource::class],         // crm\HistorySourceInterface
    'overviewContributors' => ['mailing' => MailingOverviewContributor::class], // crm\OverviewContributorInterface
    'personalLinkPatterns' => ['unsubscribe' => '~/\~unsub/~'],
    'changeSets' => ['site-blocks' => DraftTools::class],                   // tools\ChangeSetsInterface
    'pageTexts' => ['site-blocks' => PageTexts::class],                     // tools\PageTextsInterface
]],
```

A site switches an entry off with `null` under the same key. Test:
`CRM_READ_TEST=local php tests/crm-read.php` (read-only, local site).

Project-specific tools are registered in application configuration:

```php
'components' => [
    'cmsMcp' => [
        'toolProviders' => [
            \common\mcp\ProjectToolProvider::class,
        ],
        'tools' => [
            \common\mcp\tools\ProjectCommand::class,
        ],
    ],
],
```

Providers implement `McpToolProviderInterface`; individual tools implement
`McpToolInterface`.

Core tools are thin adapters. Their business logic is split between services in
`src/services`: site/theme, component settings, tree, content elements, storage
and tasks. A project can replace a core service by configuring the corresponding
`*ServiceConfig` property of `CoreToolProvider`.

OAuth scopes are checked per tool. CMS RBAC is checked as well; by default the
component requires `CmsManager::PERMISSION_ADMIN_ACCESS`. A project may map a
tool to a narrower permission through `cmsMcp.toolPermissions`.

See `AGENTS.md` for architecture, the current tool surface, project extension
rules and mandatory instructions for AI agents.
