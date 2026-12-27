"""Read only the local worker health classification; never expose its contents."""
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'context_sync'))
from worker import read_health


if __name__ == '__main__':
    try:
        print(read_health(sys.argv[1])['state'])
    except Exception:
        print('health_unavailable')
