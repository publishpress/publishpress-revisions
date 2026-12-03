# PublishPress Revisions

Maintain published content with teamwork and precision using the Revisions model to submit, moderate and schedule changes.

## Deferring database updates during a deployment

To defer the Revisions version update and pending storage repair, set this in
`wp-config.php` before WordPress loads the plugin:

```php
define('REVISIONARY_DISABLE_VERSION_UPDATE', true);
```

Once all instances are running the same release, remove the constant or set it
to `false`. The next request can run the deferred update. Keep the setting
consistent across instances sharing the database. Plugin versions released
before this constant was introduced do not honor it.

## Description

WordPress Revisions are a powerful way to track where your site has been. But what about where it's going?

To moderate or schedule changes to published posts, just install PublishPress Revisions and let the teamwork begin.  There is no need to learn or configure complex new screens. Users gain new abilities through the familiar UI of the Edit Posts screen and Gutenberg or Classic Editor. 

### New Editorial Capabilities, Smoothly Integrated
* "Contributors" can submit revisions to their own published posts.
* "Revisors" can submit revisions to posts and pages published by others.
* "Authors", "Editors" and "Administrators" can approve revisions or schedule their own revisions.
* To schedule changes to a published post, just set the desired future date before hitting Update.

### Features
* Schedule or request changes to published posts and pages using the Gutenberg (or Classic) Editor
* Revision fields include Content, Title, Excerpt, Categories, Tags, Custom Taxonomy Terms, Page Parent or Page Template
* Visually compare changes to page content and block attributes
* Pro version support submission, approval and clean comparison of changes to custom fields 
* Front-end preview display of Pending / Scheduled Revisions with Compare, Approve, and Edit buttons.
* Make further changes to Pending Revisions and Scheduled Revisions with Gutenberg or Classic Editor
* New WordPress role, "Revisor" is a moderated Editor.
* Works with site-wide WordPress Roles, or in conjunction with <a href="https://publishpress.com/permissions/">PublishPress Permissions Pro</a> for page-specific or category-specific permissions.

### Additional Features in the Pro Version

#### Page builder / front end editing integrations:

* Elementor 
* Avada Classic, Avada One
* BeaverBuilder 
* Breakdance 2.8, 3
* Bricks
* Divi 4, Divi 5
* SeedProd
* SiteOrigin Page Builder
* WPBakery

#### Block plugin integrations:

* Essential Blocks
* Kadence Blocks
* Otter Blocks
* PublishPress Blocks
* Spectra Legacy
* Stackable
* Utlimate Blocks

#### Major plugins we maintain compatibility with:

* Advanced Custom Fields
* Pods
* WPML
* The Events Calendar
* WooCommerce
* PublishPress Blocks
* Breeze
* LiteSpeed Cache
* Nitro Pack
* SpeedyCache
* W3 Total Cache
* WP Fastest Cache
* WP Super Cache
* WP Optimize
* Rank Math SEO
* Yoast SEO

#### Themes with Pro integration for custom field comparison:

* Astra
* Blocksy
* BlogHash
* Envo One
* Envo Royal
* GeneratePress
* Go
* Inspiro
* Kadence
* Lightning
* Neve
* OceanWP

## Documentation

https://publishpress.com/documentation/revisionary-start

### Guidelines

* Write a clear summary
* Write precise steps to reproduce

## How to contribute with code

* Clone the repository
* Create a new branch
* Implement and commit the code
* Create a Pull Request targeting the "development" branch adding details about your fix

We will review and contact you as soon as possible.

## License

License: [GPLv3 or later](http://www.gnu.org/licenses/gpl-3.0.html)
