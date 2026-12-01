# scripts/dev — boundary checks

Each `*-check.php` runs against a real WordPress with the Taxonomy Modeller and this module active
(`php scripts/dev/<name>-check.php [path/to/wordpress]`) and ends with exit 0 only when green; «übersprungen»/SKIP is not green.

- **Seed first:** on a fresh local test WordPress, run the stock module's `scripts/dev/seed-stock.php`, then
  `php scripts/dev/seed-manufacturing.php`, once before the checks, outside their no-write bracket. It creates the manufacturing model from `seed/manufacturing-model.json`, writes the ids
  into the option `taxmod_manufacturing_structure` and a check project, its box with every part and an order in «Bau» into
  `taxmod_mf_check_fixture`; it refuses any site
  that is not localhost/127.0.0.1, and a second run writes nothing (`seed-twice-check.php`).
- Depends on: WordPress, the modeller's abilities, `lib/no-write.php` of the modeller. Never on the live site.
