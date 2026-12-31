<?php

declare(strict_types=1);

/**
 * iHymns - api-docs.yaml must be real, parseable YAML (#2418)
 *
 * ELI5: the API description is a YAML file. One unquoted sentence with a colon and a space inside it
 * ("... required (`reason: not_allowed`)") breaks the WHOLE file, so Swagger UI and every tool reading it fail.
 * This check really parses the file with a strict parser (ruby, else python with PyYAML).
 *
 * It also refuses a key written twice in the same block. Ruby and PyYAML keep the last one without a word,
 * but the parser inside Swagger UI (js-yaml) rejects the whole file, so /manage/api-docs shows no paths.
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

/* Both programs parse the file, then walk every block looking for a repeated key. */
$rubyCheck = <<<'RUBY'
require 'yaml'
text = File.read(ARGV[0])
YAML.safe_load(text, aliases: true, permitted_classes: [Date, Time])
twice = []
walk = lambda do |node|
  if node.is_a?(Psych::Nodes::Mapping)
    seen = {}
    node.children.each_slice(2) do |key, value|
      if key.respond_to?(:value)
        twice << "line #{key.start_line + 1}: key '#{key.value}' already used on line #{seen[key.value]}" if seen[key.value]
        seen[key.value] ||= key.start_line + 1
      end
      walk.call(value)
    end
  else
    Array(node.children).each { |child| walk.call(child) }
  end
end
walk.call(Psych.parse_stream(text))
abort(twice.join("\n")) unless twice.empty?
RUBY;

$pythonCheck = <<<'PYTHON'
import sys, yaml
text = open(sys.argv[1], encoding='utf-8').read()
yaml.safe_load(text)
twice = []
def walk(node):
    if isinstance(node, yaml.MappingNode):
        seen = {}
        for key, value in node.value:
            if isinstance(key, yaml.ScalarNode):
                line = key.start_mark.line + 1
                if key.value in seen:
                    twice.append("line %d: key '%s' already used on line %d" % (line, key.value, seen[key.value]))
                seen.setdefault(key.value, line)
            walk(value)
    elif isinstance(node, yaml.SequenceNode):
        for child in node.value:
            walk(child)
walk(yaml.compose(text, Loader=yaml.SafeLoader))
sys.exit("\n".join(twice) if twice else 0)
PYTHON;

[$rc] = $run('command -v ruby');
if ($rc === 0) {
    [$code, $msg] = $run('ruby -e ' . escapeshellarg($rubyCheck) . ' ' . $arg);
    $via = 'ruby';
} else {
    [$rc2, ] = $run('python3 -c ' . escapeshellarg('import yaml'));
    if ($rc2 !== 0) {
        echo "  SKIP  neither ruby nor python3+PyYAML is installed - api-docs.yaml was NOT parsed. This is a gap, not a pass.\n";
        exit(0);
    }
    [$code, $msg] = $run('python3 -I -c ' . escapeshellarg($pythonCheck) . ' ' . $arg);
    $via = 'python';
}
if ($code !== 0) {
    echo "  FAIL  api-docs.yaml is not valid YAML, or repeats a key ($via):\n" . substr($msg, 0, 600) . "\n";
    exit(1);
}
echo "  ok    api-docs.yaml parses as strict YAML with no repeated key ($via)\n";
exit(0);
