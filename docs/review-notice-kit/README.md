# Review + email tips notice — drop-in kit

The same notice that ships in Neural Forms Lite (`modules/admin/ReviewNotice.php`
+ `modules/admin/review-notice.js`), for any other Elicus plugin.

## What it does

- Standard `notice notice-info is-dismissible`, 7 days after activation
  (time stored in the option `{id}_review_notice`), only for users with
  `manage_options`, only on the Plugins screen and the plugin's own pages.
- Line 1: "Enjoying {name}? A review on WordPress.org helps us a lot."
  Leave a review (new tab) · Maybe later (30 days) · I already did ·
  Don't ask again (both forever).
- Line 2: "Want setup tips and release news by email?" — email box
  prefilled with the admin email, "Send me tips", "One or two emails a
  month. Unsubscribe any time."
- Shown once; Maybe later or the X → hidden 30 days → shown once more
  (no Maybe later button; the X now means never) → never.
- No request leaves the site until "Send me tips" is clicked. The click is
  a nonce-checked admin-ajax call (`manage_options`); the server then POSTs
  JSON `{ email, plugin, plugin_version, site }` to `subscribe_url` and
  expects `200 {"ok":true}` → "Done. Check your inbox." Anything else shows
  "Could not sign you up right now. Please try again later." and the user
  can retry. After a successful signup only line 2 disappears.

## Add it to another plugin (5 minutes)

1. Copy both files into the plugin, side by side (the PHP loads the JS
   from its own folder with `plugins_url( 'review-notice.js', __FILE__ )`).
2. In the PHP file:
   - change `namespace NeuralForms\Admin;` to the plugin's namespace
     (or rename the class to a unique prefix, e.g. `Divi_Plus_Review_Notice`,
     if the plugin has no namespaces). **Never ship the same class name in
     two plugins** — the first one loaded would win for both.
   - replace every `'neural-forms-lite'` text domain with the plugin's.
   - change `@package`.
3. Boot it in admin (and admin-ajax) requests:

   ```php
   if ( is_admin() ) {
       \Vendor\Plugin\ReviewNotice::boot( array(
           'id'            => 'divi_plus',           // option + ajax prefix, unique per plugin
           'name'          => 'Divi Plus',           // shown in "Enjoying …?"
           'slug'          => 'divi-plus',           // WordPress.org slug → review link + `plugin`
           'version'       => DIVI_PLUS_VERSION,     // sent as plugin_version
           'pages'         => array( 'divi-plus' ),  // admin.php?page= prefixes of the plugin's screens
           'exclude'       => array(),               // page slugs to skip (e.g. a deactivation survey)
           'subscribe_url' => 'https://neuralforms.ai/wp-json/nf/v1/subscribe',
       ) );
   }
   ```

4. In the activation hook: `ReviewNotice::record_activation( 'divi_plus' );`
   (existing installs start counting from their first admin page load after
   the update).
5. In `uninstall.php`: `delete_option( 'divi_plus_review_notice' );`
6. readme.txt: add the "email tips" entry to **External services** (copy
   the Neural Forms Lite wording) and a changelog line.
7. If the plugin strips other plugins' notices on its own screens, nothing
   to do: the notice registers at `in_admin_header` priority `PHP_INT_MAX`,
   after any stripping.

## Check before shipping

- `php -l` both PHP files; Plugin Check (`plugin-check.ruleset.xml`,
  `plugin-review.xml`) reports 0 issues on the Lite copy.
- Lite's tests: `tests/ReviewNoticeTest.php` (timing + rules) — copy and
  change the require path.
- To see it without waiting 7 days, set the option's `activated` to
  8 days ago, e.g. `wp option update {id}_review_notice '{"activated":1}' --format=json`,
  and delete the option afterwards.
