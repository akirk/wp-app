"""Verify pause exclusions in both loaders against real WordPress; restore every mutation."""
import os
from pathlib import Path
import subprocess

root = Path(__file__).resolve().parents[2]
cases = [
    (Path('/tmp/wordpress/wp-content/mu-plugins/wp-app-recovery.php'),
     'Recovery Mode must exclude the newer provider'),
    (Path('/tmp/wordpress/wp-content/plugins/runtime-early/vendor/akirk/wp-app/src/bootstrap.php'),
     'The bundled bootstrap must not load an explicitly selected paused provider indirectly'),
]
for path, expected in cases:
    original = path.read_text()
    try:
        before = "isset( $paused[ explode( '/', $plugin )[0] ] )"
        if before not in original:
            raise RuntimeError('Mutation target missing in ' + str(path))
        path.write_text(original.replace(before, 'false', 1))
        result = subprocess.run(
            ['wp', '--path=/tmp/wordpress', '--skip-plugins', 'eval-file', str(root / 'tests/integration/runtime-recovery.php')],
            text=True, capture_output=True, env={**os.environ, 'WPAPPS_ISOLATED_TESTS': '1'},
        )
        if result.returncode == 0 or expected not in result.stdout + result.stderr:
            raise RuntimeError('Regression was not detected: ' + expected + '\n' + result.stdout + result.stderr)
        print('Detected regression: ' + expected)
    finally:
        path.write_text(original)
