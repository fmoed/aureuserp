# Assets & Custody Management Plugin (`plugins/webkul/assets`)

A comprehensive plugin for managing enterprise assets, employee & site custody, custody vouchers (`CustodyDocument`), and immutable movement ledgers in **AureusERP**. Built for Laravel 13, Filament 5, Livewire 4, and Pest 4, and kept separate from commercial inventory (`products_products` / `inventories`).

---

## 1. 4-Layer Architecture & Core Models

The plugin strictly separates the **Asset Register & Warehouse Stock (`assets`)** from **Active Custody Slices (`asset_custodies`)**, **Printable Custody Documents (`custody_documents`)**, and the **Immutable Audit Ledger (`asset_movements`)**:

```mermaid
flowchart TD
    Cat["Asset Categories<br/>AssetCategory"] --> Prod["Asset Products / Catalog<br/>AssetProduct (type + tracking_mode)"]
    Prod --> Asset["1. Asset Register & Warehouse Stock<br/>Asset (assets)"]
    Asset -->|"Stock in Warehouse (available_quantity)"| WH["Warehouses<br/>AssetWarehouse"]
    Asset -->|"Custody Slices (custodies)"| Custody["2. Active Custody Ledger<br/>AssetCustody (asset_custodies)"]
    Custody -->|"Employee + CustodyZone / Fixed AssetLocation"| Site["Sites & Locations<br/>AssetSite"]
    Doc["3. Multi-Line Custody Vouchers<br/>CustodyDocument + Lines (CUS-00001)"] -->|"Confirms Atomically"| Custody
    Doc -->|"Generates Audit Rows"| Mov["4. Immutable Movement Ledger<br/>AssetMovement (asset_movements)"]
```

| Layer / Model | Database Table | Responsibility |
| :--- | :--- | :--- |
| [`AssetCategory`](src/Models/AssetCategory.php) | `asset_categories` | Unlimited category tree hierarchy (`parent_id`, `full_name`, `parent_path`) with cycle protection. |
| [`AssetProduct`](src/Models/AssetProduct.php) | `asset_products` | Master catalog (`type`: `Asset` / `Consumable`, `tracking_mode`: `Unit` / `Quantity`, `default_accounting_treatment`: `Capitalized` / `Expensed`). Catalog lives inside **Configurations**. |
| [`Asset`](src/Models/Asset.php) | `assets` | Physical register & warehouse stock (`asset_tag`, `serial_no`, `initial_quantity`, `available_quantity`, `unit_cost`, `cost`, `accounting_treatment`, `warehouse_id`). Holds **zero** custody holder columns. |
| [`AssetCustody`](src/Models/AssetCustody.php) | `asset_custodies` | Active custody slices linking an `Asset` to an `employee_id` and/or `site_id` with slice `quantity` and `condition`. Supports multiple concurrent holders for quantity-tracked assets (`AssetTrackingMode::Quantity`) and is hard-deleted when a slice quantity reaches `0`. |
| [`CustodyDocument`](src/Models/CustodyDocument.php) / [`CustodyDocumentLine`](src/Models/CustodyDocumentLine.php) | `custody_documents`, `custody_document_lines` | Multi-line official custody vouchers (`Issue`, `Return`, `Transfer`, `WriteOff`) with `Draft -> Confirmed / Cancelled` workflow, auto-numbering (`CUS-00001`), post-confirm immutability, multi-zone employee clearance (`loadEmployeeCustodies`), and A4 PDF printing (`PrintCustodyDocumentAction`). |
| [`AssetMovement`](src/Models/AssetMovement.php) | `asset_movements` | Immutable ledger linking every physical transition (`Registered`, `Issued`, `Transferred`, `Returned`, `Scrapped`, `Lost`) back to its `custody_document_id` and `custody_document_line_id`. |
| [`AssetWarehouse`](src/Models/AssetWarehouse.php) / [`AssetSite`](src/Models/AssetSite.php) | `asset_warehouses`, `asset_sites`, `asset_site_types` | Storage warehouses for `Available` stock vs operational sites (`CustodyZone` for employee custody, `AssetLocation` for fixed site deployments). |

### Top-Level Navigation (5 Tabs)
1. **Assets (`AssetResource`)** — Master register, stock quantities, label printing (`PrintAssetLabelsAction`), and quick custody actions (which create & confirm single-line `CustodyDocument` records under the hood).
2. **Custody (`Custody` Cluster)** — `AssetCustodyResource` (`Active Custodies`, including bulk return) + `CustodyDocumentResource` (`Custody Documents`).
3. **Movements (`AssetMovementResource`)** — Immutable movement audit log with Excel export.
4. **Configurations (`Configurations` Cluster)** — `AssetWarehouseResource`, `AssetSiteResource`, `ProductResource`, `AssetCategoryResource`.
5. **Settings (`ManageAssets` Cluster)** — `ManageAssets`, `ManageCustody`, `ManageGovernance`, `ManageWarehouses`.

---

## 2. Installation, Testing & Formatting

```bash
# Install plugin migrations, settings, and role permissions
php artisan assets:install --no-interaction

# Run all plugin feature tests (Pest 4)
php artisan test plugins/webkul/assets/tests --compact

# Format code with Laravel Pint
vendor/bin/pint plugins/webkul/assets --format agent
```

---

## 3. Concurrency, Integrity & Accounting Rules

- **Atomic Custody Engine ([`CustodyDocumentService`](src/Services/CustodyDocumentService.php) & [`AssetCustodyService`](src/Services/AssetCustodyService.php)):** All document confirmations and quick actions (`issue`, `transfer`, `return`, `scrap`, `markLost`, `bulkRegister`) execute inside `DB::transaction()` with sorted `lockForUpdate()` row locking on both `assets` and `asset_custodies` to prevent deadlocks and overselling.
- **Quantity Accounting Conservation:** Across all durable assets, `initial_quantity` minus written-off quantities equals `available_quantity + sum(asset_custodies.quantity)`.
- **Capitalization Classification ([`AssetAccountingTreatment`](src/Enums/AssetAccountingTreatment.php)):** Durable assets resolve as `Capitalized` or `Expensed` via product defaults or `AssetSettings::$capitalization_threshold`; consumables are always `Expensed`.
- **RBAC Separation ([`RolePermissionSeeder`](database/seeders/RolePermissionSeeder.php)):** `Custody Officer` and `Custody Manager` operate on `AssetCustody` and `CustodyDocument` without write access to the `Asset` master register or `AssetProduct` catalog.
