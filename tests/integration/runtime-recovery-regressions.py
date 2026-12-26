"""Prove security regressions fail against real WordPress; always restore the companion."""
import os
from pathlib import Path
import subprocess

root = Path(__file__).resolve().parents[2]
# The installed standalone copy supplies the class before eval-file runs.
companion = Path('/tmp/wordpress/wp-content/mu-plugins/wp-app-recovery.php')
original = companion.read_text()
cases = [
    ('isset( $paused[ $slug ] )', 'false', 'Recovery Mode must exclude the newer provider'),
    ("! hash_equals( $grant['cookie_hash'] ?? '', hash( 'sha256', $cookie ) )", 'false', 'A trial must not work with another or altered login cookie'),
]
try:
    for before, after, expected in cases:
        if before not in original:
            raise RuntimeError('Mutation target missing: ' + before)
        companion.write_text(original.replace(before, after, 1))
        result = subprocess.run(
            ['wp', '--path=/tmp/wordpress', '--skip-plugins', 'eval-file', str(root / 'tests/integration/runtime-recovery.php')],
            text=True, capture_output=True, env={**os.environ, 'WPAPPS_ISOLATED_TESTS': '1'},
        )
        if result.returncode == 0 or expected not in result.stdout + result.stderr:
            raise RuntimeError('Regression was not detected: ' + expected + '\n' + result.stdout + result.stderr)
        print('Detected regression: ' + expected)
finally:
    companion.write_text(original)
