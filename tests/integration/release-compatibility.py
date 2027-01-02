"""Build real Composer bundles and exercise each release combination in fresh WordPress."""
import argparse
import itertools
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile

REPO = Path(__file__).resolve().parents[2]
PINS = json.loads((REPO / 'tests/integration/release-compatibility.json').read_text())
RUNNER = REPO / 'tests/integration/release-compatibility.php'
CONSUMER = REPO / 'tests/fixtures/release-consumer.php'


def command(args, **kwargs):
    result = subprocess.run([str(x) for x in args], text=True, capture_output=True, **kwargs)
    if result.returncode:
        raise RuntimeError('Command failed: ' + ' '.join(map(str, args)) + '\n' + result.stdout + result.stderr)
    return result.stdout


def version(directory):
    source = (directory / 'src/functions.php').read_text()
    match = re.search(r"define\(\s*['\"]WP_APP_VERSION['\"]\s*,\s*['\"](\d+\.\d+\.\d+)['\"]", source)
    if not match:
        raise RuntimeError('A declared stable runtime version is required: ' + str(directory))
    return match[1]


def numeric(value):
    return tuple(map(int, value.split('.')))


class Matrix:
    def __init__(self, wordpress, work):
        self.wordpress = wordpress
        self.work = work
        self.plugins = wordpress / 'wp-content/plugins'
        self.mu = wordpress / 'wp-content/mu-plugins/wp-app-release-recovery.php'
        self.packages = {}
        self.slots = {}
        self.results = []
        self.case = 0

    def prepare(self):
        for name, metadata in {**PINS, 'candidate': {'automatic_selection': True, 'switchable': True}}.items():
            source = self.work / 'sources' / name
            source.mkdir(parents=True)
            if name == 'candidate':
                # Build a release-like artifact without changing its declared version.
                manifest = json.loads((REPO / 'composer.json').read_text())
                for item in ['composer.json', 'src', 'assets', 'languages']:
                    path = REPO / item
                    if path.is_dir():
                        shutil.copytree(path, source / item)
                    elif path.is_file():
                        shutil.copy2(path, source / item)
                reference = command(['git', 'rev-parse', 'HEAD'], cwd=REPO).strip()
            else:
                reference = metadata['commit']
                archive = self.work / (name + '.tar')
                command(['git', 'archive', '--format=tar', '--output=' + str(archive), reference], cwd=REPO)
                command(['tar', '-xf', archive, '-C', source])
                manifest = json.loads((source / 'composer.json').read_text())
            declared = version(source)
            if name != 'candidate' and declared != name.removeprefix('v'):
                raise RuntimeError('Pinned release version mismatch: ' + name)
            bundles = {}
            for slot in ['compat-a', 'compat-b', 'compat-c']:
                bundle = self.work / 'bundles' / name / slot
                bundle.mkdir(parents=True)
                # Each consumer has its own Composer initialization class, as
                # independently built plugins do, even with identical libraries.
                (bundle / 'composer.json').write_text(json.dumps({
                    'name': 'wp-app-tests/' + slot, 'version': '1.0.0',
                    'config': {'autoloader-suffix': 'WpAppRelease' + slot.replace('-', '_')},
                    'require': {'akirk/wp-app': declared},
                    'repositories': {
                        'bundle': {'type': 'path', 'url': str(source), 'options': {
                            'symlink': False, 'versions': {'akirk/wp-app': declared}}},
                        'packagist.org': False,
                    },
                }))
                shutil.copy2(CONSUMER, bundle / 'main.php')
                command(['composer', 'install', '--working-dir=' + str(bundle), '--no-dev', '--no-plugins', '--no-scripts', '--no-interaction', '--no-progress'])
                installed = json.loads((bundle / 'vendor/composer/installed.json').read_text())['packages']
                if len(installed) != 1 or installed[0]['name'] != 'akirk/wp-app' or installed[0]['version'].lstrip('v') != declared:
                    raise RuntimeError('Composer installed an unexpected package: ' + name)
                bundles[slot] = bundle
            self.packages[name] = {**metadata, 'version': declared, 'bundles': bundles, 'reference': reference}
            print('Prepared', name, declared, reference, 'with', len(manifest['autoload']['files']), 'original autoload files', flush=True)

    def install(self, mapping):
        for slot in list(self.slots):
            if slot not in mapping:
                shutil.rmtree(self.plugins / slot)
        for slot, package in mapping.items():
            if self.slots.get(slot) == package:
                continue
            shutil.rmtree(self.plugins / slot, ignore_errors=True)
            shutil.copytree(self.packages[package]['bundles'][slot], self.plugins / slot)
        self.slots = dict(mapping)

    def automatic_winner(self, order):
        winner = order[0]
        if self.packages[self.slots[winner]]['automatic_selection']:
            first_version = numeric(self.packages[self.slots[winner]]['version'])
            for slot in order:
                candidate = numeric(self.packages[self.slots[slot]]['version'])
                if candidate[0] == first_version[0] and candidate > numeric(self.packages[self.slots[winner]]['version']):
                    winner = slot
        return winner

    def run(self, name, order, *, phase='boot', selection='', keep_selection=False, mu=False, expected=None, mutation=None):
        self.case += 1
        self.mu.parent.mkdir(parents=True, exist_ok=True)
        if mu:
            shutil.copy2(REPO / 'tools/wp-app-recovery.php', self.mu)
        else:
            self.mu.unlink(missing_ok=True)
        chosen = expected or self.automatic_winner(order)
        package = self.slots[chosen]
        data = {
            'name': name, 'wordpress': str(self.wordpress), 'order': order,
            'phase': phase, 'expected': chosen,
            'expected_version': self.packages[package]['version'],
            'strict_origins': package == 'candidate',
        }
        if not keep_selection:
            data['selection'] = selection
        scenario = self.work / 'scenario.json'
        scenario.write_text(json.dumps(data))
        print(f'[{self.case}] {name}: {order} -> {chosen} ({package})', flush=True)
        command(['wp', '--path=' + str(self.wordpress), '--skip-plugins', 'eval-file', RUNNER, scenario])
        target = self.plugins / order[0] / 'vendor/akirk/wp-app/src/bootstrap.php'
        original = target.read_text() if mutation else None
        try:
            if mutation:
                before = "version_compare( $candidate_version, $version, '>' )"
                if before not in original:
                    raise RuntimeError('Tie-regression mutation target is missing.')
                target.write_text(original.replace(before, "version_compare( $candidate_version, $version, '>=' )", 1))
            result = subprocess.run(['php', '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', str(RUNNER), str(scenario)], text=True, capture_output=True)
            if mutation:
                if result.returncode == 0 or 'Runtime origin mismatch' not in result.stdout + result.stderr:
                    raise RuntimeError('The equal-version regression was not detected.\n' + result.stdout + result.stderr)
                print('Detected regression: equal versions incorrectly select the later copy.', flush=True)
                self.results.append({'name': name, 'mutation_detected': True})
                return
            if result.returncode:
                raise RuntimeError(result.stdout + result.stderr)
            lines = [line for line in result.stdout.splitlines() if line.startswith('{')]
            if not lines:
                raise RuntimeError('No successful request result.\n' + result.stdout + result.stderr)
            output = json.loads(lines[-1])
            self.results.append(output)
            print(json.dumps(output), flush=True)
        finally:
            if original is not None:
                target.write_text(original)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--wordpress', type=Path, default=Path('/tmp/wordpress-release'))
    parser.add_argument('--report', type=Path, default=Path('/tmp/wp-app-release-compatibility.json'))
    parser.add_argument('--extended', action='store_true', default=os.environ.get('GITHUB_EVENT_NAME') == 'schedule' or os.environ.get('WP_APP_RELEASE_EXTENDED') == 'true')
    args = parser.parse_args()
    if os.environ.get('WPAPPS_ISOLATED_TESTS') != '1':
        raise RuntimeError('Requires WPAPPS_ISOLATED_TESTS=1 and disposable WordPress.')
    with tempfile.TemporaryDirectory(prefix='wp-app-release-') as temporary:
        matrix = Matrix(args.wordpress.resolve(), Path(temporary))
        try:
            matrix.prepare()
            for release in PINS:
                for order in [['compat-a', 'compat-b'], ['compat-b', 'compat-a']]:
                    matrix.install({'compat-a': release, 'compat-b': 'candidate'})
                    matrix.run(release + ' / candidate automatic', order)
                matrix.run(release + ' explicit historical pin', ['compat-b', 'compat-a'], selection='compat-a/main.php', expected='compat-a' if PINS[release]['switchable'] else 'compat-b')
                matrix.run(release + ' legacy-first MU candidate pin', ['compat-a', 'compat-b'], selection='compat-b/main.php', mu=True, expected='compat-b')
            pairs = itertools.combinations(PINS, 2) if args.extended else [(next(iter(PINS)), next(reversed(PINS)))]
            for older, newer in pairs:
                matrix.install({'compat-a': older, 'compat-b': newer, 'compat-c': 'candidate'})
                for order in itertools.permutations(matrix.slots):
                    matrix.run(older + ' / ' + newer + ' / candidate', list(order))
            for release in PINS:
                matrix.install({'compat-a': release, 'compat-b': release})
                matrix.run(release + ' before upgrade', ['compat-a', 'compat-b'], phase='seed')
                matrix.install({'compat-a': release, 'compat-b': 'candidate'})
                matrix.run(release + ' upgrade only second plugin', ['compat-a', 'compat-b'], phase='verify', keep_selection=True)
                matrix.run(release + ' candidate loads first after upgrade', ['compat-b', 'compat-a'], phase='verify', keep_selection=True)
                matrix.run(release + ' save historical provider', ['compat-b', 'compat-a'], phase='verify', selection='compat-a/main.php', expected='compat-a' if PINS[release]['switchable'] else 'compat-b')
                matrix.install({'compat-a': 'candidate', 'compat-b': 'candidate'})
                matrix.run(release + ' upgrade selected provider in place', ['compat-b', 'compat-a'], phase='verify', keep_selection=True, expected='compat-a')
                matrix.run(release + ' deactivate selected provider', ['compat-b'], phase='verify', keep_selection=True, expected='compat-b')
            matrix.install({'compat-a': 'candidate', 'compat-b': 'candidate'})
            matrix.run('equal candidate versions retain the first copy', ['compat-a', 'compat-b'])
            matrix.run('equal-version regression control', ['compat-a', 'compat-b'], mutation=True)
            print(f'Passed {len(matrix.results)} release compatibility checks.', flush=True)
        finally:
            args.report.parent.mkdir(parents=True, exist_ok=True)
            args.report.write_text(json.dumps({
                'packages': {name: {key: value for key, value in item.items() if key != 'bundles'} for name, item in matrix.packages.items()},
                'extended': args.extended, 'results': matrix.results,
            }, indent=2))
            matrix.mu.unlink(missing_ok=True)


if __name__ == '__main__':
    main()
