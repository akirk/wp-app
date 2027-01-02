"""Verify pause exclusions and legacy diagnostics against real WordPress; restore mutations."""
import os
from pathlib import Path
import subprocess

root = Path(__file__).resolve().parents[2]
pause = "isset( $paused[ explode( '/', $plugin )[0] ] )"
cases = [
    (Path('/tmp/wordpress/wp-content/mu-plugins/wp-app-recovery.php'), pause, 'false', [],
     'Recovery Mode must exclude the newer provider'),
    (Path('/tmp/wordpress/wp-content/plugins/runtime-early/vendor/akirk/wp-app/src/bootstrap.php'), pause, 'false', [],
     'The bundled bootstrap must not load an explicitly selected paused provider indirectly'),
    (Path('/tmp/wordpress/wp-content/plugins/runtime-newer/vendor/akirk/wp-app/src/class-settings.php'),
     "defined( 'WP_APP_VERSION' ) ? WP_APP_VERSION : ''", "''", ['legacy'],
     'Site Health must identify the runtime loaded by a legacy bootstrap'),
]
for path, before, after, scenario, expected in cases:
    original = path.read_text()
    try:
        if before not in original:
            raise RuntimeError('Mutation target missing in ' + str(path))
        path.write_text(original.replace(before, after, 1))
        result = subprocess.run(
            ['wp', '--path=/tmp/wordpress', '--skip-plugins', 'eval-file', str(root / 'tests/integration/runtime-recovery.php'), *scenario],
            text=True, capture_output=True, env={**os.environ, 'WPAPPS_ISOLATED_TESTS': '1'},
        )
        if result.returncode == 0 or expected not in result.stdout + result.stderr:
            raise RuntimeError('Regression was not detected: ' + expected + '\n' + result.stdout + result.stderr)
        print('Detected regression: ' + expected)
    finally:
        path.write_text(original)
