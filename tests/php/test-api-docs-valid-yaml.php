<?php

declare(strict_types=1);

/**
 * iHymns - api-docs.yaml must be real, parseable YAML (#2418)
 *
 * ELI5: the API description is a YAML file. One unquoted sentence with a colon and a space inside it
 * ("... required (`reason: not_allowed`)") breaks the WHOLE file, so Swagger UI and every tool reading it fail.
 * This check really parses the file with a strict parser (ruby, else python with PyYAML).
 * If neither parser exists it says SKIP loudly - that is a gap, not a pass.
 *
 *   php tests/php/test-api-docs-valid-yaml.php [path-to-yaml]
 */

$file = $argv[1] ?? dirname(__DIR__, 2) . '/appWeb/public_html/api-docs.yaml';
if (!is_file($file)) { fwrite(STDERR, "FAIL  file not found: $file\n"); exit(1); }

$run = static function (string $cmd): array {
    exec($cmd . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
$arg = escapeshellarg($file);

[$rc] = $run('command -v ruby');
if ($rc === 0) {
    [$code, $msg] = $run('ruby -ryaml -e ' . escapeshellarg('YAML.safe_load(File.read(ARGV[0]), aliases: true, permitted_classes: [Date, Time])') . ' ' . $arg);
    $via = 'ruby';
} else {
    [$rc2, ] = $run('python3 -c ' . escapeshellarg('import yaml'));
    if ($rc2 !== 0) {
        echo "  SKIP  neither ruby nor python3+PyYAML is installed - api-docs.yaml was NOT parsed. This is a gap, not a pass.\n";
        exit(0);
    }
    [$code, $msg] = $run('python3 -I -c ' . escapeshellarg('import sys,yaml; yaml.safe_load(open(sys.argv[1]))') . ' ' . $arg);
    $via = 'python';
}
if ($code !== 0) {
    echo "  FAIL  api-docs.yaml is not valid YAML ($via):\n" . substr($msg, 0, 600) . "\n";
    exit(1);
}
echo "  ok    api-docs.yaml parses as strict YAML ($via)\n";
exit(0);
