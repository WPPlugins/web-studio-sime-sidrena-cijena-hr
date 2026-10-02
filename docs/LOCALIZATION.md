# Native WordPress localization

The official text domain is `web-studio-sime-sidrena-cijena-hr`.
Real UI call sites use literal English msgids and WordPress `__()` / `_n()`.
WordPress.org extracts these calls directly for translate.wordpress.org;
the QA POT is not a runtime dictionary or a release requirement.

## Explicit plugin language

Settings > Interface language retains `hr` and `en`, defaulting to Croatian.
This choice is independent of WordPress site and user locales. English uses
canonical source messages in `en_US`; Croatian uses the native `hr` locale
(not `hr_HR`). Other site locales do not silently override this choice.

`SCHR_I18n::text()` scopes the WordPress 6.5+ translation controller locale
only while a native gettext callback runs and restores the prior locale in
`finally`. It does not switch the site's locale or translate the whole HTML.
There is no custom HR/EN UI dictionary.

Real Croatian PO/MO files are bundled in `languages/` so the intentional
default Croatian interface works even without a WordPress Croatian pack.
Downloaded WordPress.org Croatian translations are loaded first; the
bundled MO supplies missing translations. Native gettext filters still apply.
No separate English translation file is needed.

## Preserved public and data behavior

Admin navigation, settings, onboarding, notices, product/variation controls,
technical messages and optional 30-day price captions use the explicit choice.
The public digital catalogue deliberately requests Croatian translations.
Built-in public price labels (`Dodatna cijena`, `Sidrena cijena`, `MPC na dan`)
and administrator-entered business text retain their original values. Changing
the interface language does not translate or rewrite stored form values.
CSV/XML column names, identifiers, dates, prices, names and REST schema keys
are protocol/business data and are not translated. REST/feed error messages
use the plugin choice. The validation messages embedded in REST item data
retain their existing Croatian values in both interface languages. The default
special-sale name remains stored as `Akcijska prodaja`, independent of the UI
language. This FREE plugin does not send notification emails.

## JavaScript and add-on compatibility

Admin JS receives already translated native PHP gettext strings through
`wp_localize_script`, including native `_n()` templates for the supported
Croatian/English count forms. JS uses textContent and numbered placeholders;
it has no parallel Croatian message fallback dictionary. Frontend JS receives
escaped product HTML from PHP and has no translatable text of its own.

The released Woo PRO 1.0.1 add-on calls the old `tr()` method once for its
help action link. A deprecated narrow adapter preserves that call using a
literal native gettext message. Other external strings are returned untouched;
new integrations should use `text()` with literal native gettext at the call site.
Legacy public-value normalization remains data migration, not UI translation.
