<?php
/** The vendored review contract stays byte-identical to revision 7. */
declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
    $bytes = file_get_contents($root . '/' . $path);
    if (!is_string($bytes)) throw new RuntimeException('Unreadable vendored file: ' . $path);
    return $bytes;
};
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    if (!$condition) throw new RuntimeException($message);
    $assertions++;
};

$manifest = json_decode($read('tests/review-v1/manifest.json'), true, 64, JSON_THROW_ON_ERROR);
$assert('1' === $manifest['contract'] && 7 === $manifest['revision'], 'the vendored manifest names contract revision 7');
$assert('sha256:b72b98d6d7e7e7d2e7b8f135d98e57911cc8e550bfa660f5a536d0d72dfc2671' === $manifest['sourceRevision'], 'the vendored manifest keeps its pinned sourceRevision');
$assert(1 === preg_match('/^\s*const\s+REVISION\s*=\s*7\s*;/m', $read('wp-content/plugins/iarf-network/inc/review-v1/class-translation-review-v1.php')), 'the vendored helper declares revision 7');

foreach ($manifest['files'] as $file => $hash) {
    $assert(is_string($file) && is_string($hash), 'every manifest entry names a file and a hash');
    $vendored = str_starts_with($file, 'conformance/') || str_starts_with($file, 'schemas/') || str_starts_with($file, 'fixtures/') || str_starts_with($file, 'examples/')
        ? 'tests/review-v1/' . $file
        : 'wp-content/plugins/iarf-network/inc/review-v1/' . $file;
    $assert(hash_file('sha256', $root . '/' . $vendored) === $hash, 'vendored bytes match the manifest: ' . $vendored);
}

$assert(hash_file('sha256', $root . '/tests/review-v1/schemas/review-v1.schema.json') === 'fe71efa1e477218902dd9574b13dd84b3364aef1f1875215fe2af5afc4da6e81', 'the schema is the canonical bytes');
$assert(hash_file('sha256', $root . '/tests/review-v1/conformance/class-translation-review-conformance-v1.php') === '423707aa1e2103c21c599d6e2a82bd2ede5189f84273e9d7c49f244443df88b2', 'the PHP validator is the canonical bytes');
$assert(hash_file('sha256', $root . '/tests/review-v1/conformance/validator.mjs') === '2bdaf69505d04fa57c5001788a465960b78301c5595447c99a1fcced31870043', 'the JavaScript validator is the canonical bytes');
$assert(is_file($root . '/scripts/review-vendor.mjs'), 'the vendor script is present where the gate runs it');
$assert(is_file($root . '/review.config.json') && is_file($root . '/wp-content/plugins/iarf-network/review.config.json'), 'both vendor configurations are present');
$conformance = json_decode($read('review.config.json'), true);
$php = json_decode($read('wp-content/plugins/iarf-network/review.config.json'), true);
$assert(['conformance'] === $conformance['groups'] && 'tests/review-v1' === $conformance['vendorDir'], 'the repository config vendors the conformance group for tests');
$assert(['php', 'ui'] === $php['groups'] && 'inc/review-v1' === $php['vendorDir'], 'the plugin config vendors the helper and the interface parts');

/* The vendored validator reads the vendored schema and refuses nothing valid. */
require $root . '/tests/review-v1/conformance/class-translation-review-conformance-v1.php';
$schema = json_decode($read('tests/review-v1/schemas/review-v1.schema.json'), true, 64, JSON_THROW_ON_ERROR);
$validator = new IARF_Translation_Review_Conformance_V1($schema);
$example = json_decode($read('tests/review-v1/examples/item_changed.json'), true, 64, JSON_THROW_ON_ERROR);
$assert([] === $validator->validate('item_changed', $example), 'the vendored validator accepts a vendored example');
$assert([] !== $validator->validate('item_changed', ['language' => 'pl']), 'the vendored validator refuses an incomplete value');

echo 'Review vendor test passed (' . $assertions . " assertions).\n";
