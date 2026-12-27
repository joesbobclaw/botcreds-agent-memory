"""Generate a macOS user LaunchAgent plan; installation/backup stays an explicit owner action."""
from pathlib import Path
import plistlib

LABEL = 'com.botcreds.agent-memory-sync'


def launchd_plan(python, worker, config, credential, health, log, interval=15):
    paths = [python, worker, config, credential, health, log]
    if any(not isinstance(p, str) or not Path(p).is_absolute() for p in paths):
        raise ValueError('Explicit absolute paths required')
    if type(interval) is not int or not 1 <= interval <= 300:
        raise ValueError('Invalid worker interval')
    directory = str(Path(config).parent)
    if Path(health).parent != Path(directory) or Path(log).parent != Path(directory):
        raise ValueError('Health and log must stay with private configuration')
    return dict(Label=LABEL, ProgramArguments=[python, worker, '--config', config,
                '--credential-file', credential, '--health', health, '--log', log,
                '--interval', str(interval)], WorkingDirectory=directory,
                RunAtLoad=True, KeepAlive=True, ThrottleInterval=10, ExitTimeOut=60,
                Umask=0o077, StandardOutPath='/dev/null', StandardErrorPath='/dev/null')


def plist_bytes(*args, **kwargs):
    return plistlib.dumps(launchd_plan(*args, **kwargs), sort_keys=False)
