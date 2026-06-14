# Jet Service Creator

Frontend multi-step wizard (WordPress Interactivity API) that creates **JetAppointments services** as **WooCommerce products** in the **Appointment** category. All data exchange goes through `admin-ajax.php`.

## Requirements

- WordPress 6.5+ (Interactivity API / script modules)
- WooCommerce (JetAppointments in WooCommerce mode — appointments are products)
- JetAppointments Booking
- A registered `speciality` taxonomy attached to products

## Usage

1. Install and activate the plugin.
2. Put `[jet_service_creator]` on any page.
3. The form is shown only to users with the `publish_products` capability.

## Pages

1. **Basic information** — name, slug (auto-generated, editable), short + long description
2. **Speciality** — dual-list picker (Available ⇄ Selected), terms loaded from the `speciality` taxonomy via admin-ajax
3. **Pricing** — regular price of the product
4. **Schedule** — slot duration, booking range (days ahead), per-weekday on/off with start–end times, days-off list
5. **Review** — read-only summary of everything; **Create service** submits via admin-ajax

## Admin-ajax actions

| Action | Method | Purpose |
|---|---|---|
| `jsc_get_specialities` | GET | Returns `{ terms: [{id, name}] }` for the Speciality taxonomy |
| `jsc_create_service` | POST | Creates the product, assigns category + speciality terms, writes `jet_apb_post_meta` |

Both actions are nonce-protected (`jsc_nonce`) and capability-checked.

## Filters

| Filter | Default | Purpose |
|---|---|---|
| `jsc/speciality_taxonomy` | `speciality` | Taxonomy slug used on page 2 |
| `jsc/required_capability` | `publish_products` | Who may use the form |
| `jsc/required_fields` | `[name, price]` | Mandatory fields — drives both the HTML `required` attributes and the server-side checks |
| `jsc/product_category` | `Appointment` | Product category the service is added to (created if missing) |
| `jsc/product_status` | `publish` | Status of the created product |
| `jsc/jet_apb_post_meta` | — | Adjust the JetAppointments meta structure before saving |

## Important: JetAppointments meta structure

The schedule is written to the product's `jet_apb_post_meta` as:

```php
[
  'custom_schedule' => [
    'use_custom_schedule' => true,
    'default_slot'        => 3600,            // seconds
    'booking_period'      => 30,              // days ahead
    'working_hours'       => [ 'monday' => [ ['from' => '09:00', 'to' => '17:00'] ], ... ],
    'days_off'            => [ '06/24/2026' => [ 'name' => 'Day off', ... ] ],
  ],
]
```

The exact keys can differ slightly between JetAppointments versions. Create one service via the JetAppointments UI, inspect its `jet_apb_post_meta` row in `wp_postmeta`, and adapt the structure via the `jsc/jet_apb_post_meta` filter if needed.

## Files

```
jet-service-creator/
├── jet-service-creator.php        # bootstrap, shortcode, markup, Interactivity state
├── includes/class-jsc-ajax.php    # admin-ajax handlers
└── assets/
    ├── js/frontend.js             # Interactivity API store (module)
    └── css/frontend.css           # wizard styles
```
