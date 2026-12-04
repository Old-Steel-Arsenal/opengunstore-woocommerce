# OpenGunstore for WooCommerce

WooCommerce plugin for firearms dealers: FFL dealer search at checkout, split shipping for mixed carts, signed FFL copies and per-firearm serial numbers. It connects to the [OpenGunstore POS](https://github.com/Old-Steel-Arsenal/opengunstore) when one is configured.

Documentation: <https://opengunstore.com/docs>

## Install

Download `opengunstore-X.Y.Z.zip` from [Releases](https://github.com/Old-Steel-Arsenal/opengunstore-woocommerce/releases) and upload it under Plugins › Add New › Upload Plugin. Later versions appear in the WordPress updates screen.

Requires WordPress 6.0+, WooCommerce and PHP 8.1+.

## Bundled data

- `data/ffl-list-*.csv.gz`: ATF's public Listing of Federal Firearms Licensees, used for dealer search when no data service is configured. Upload a newer monthly listing on the OpenGunstore Home page.
- `data/zip-centroids.csv.gz`: U.S. Census Bureau ZCTA Gazetteer ZIP centroids.

## Development

```
plugin/                 dev scaffold: wp-env, composer, PHPUnit, JS tests
plugin/opengunstore/    the plugin itself
```

```bash
cd plugin
composer install
vendor/bin/phpunit tests/unit
vendor/bin/phpcs -q
npm ci && npm run test:js
npm run start            # local WordPress + WooCommerce on :8888 (wp-env)
```

Block sources are built with `npm run build` in `plugin/opengunstore/block`, `plugin/opengunstore/admin/app` and `plugin/opengunstore/includes/seo/editor`; the `build/` output is committed.

## Release

Bump the version in `opengunstore.php`, `readme.txt` (Stable tag and changelog) and `block/src/block.json` + `block/build/block.json`, merge, then push a tag `vX.Y.Z`. The release workflow runs the tests and attaches `opengunstore-X.Y.Z.zip` to the GitHub Release.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
