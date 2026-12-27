"""Bounded operator-selected command protocol. Never selects or executes a command from source/model output."""
import json
import os
import selectors
import signal
import subprocess
import time


def run_processor(packet, command, *, processor_reviewed=False, timeout=30):
    if not processor_reviewed:
        raise ValueError('Explicit operator review of the processor command is required')
    if (not isinstance(command, list) or not 1 <= len(command) <= 16
            or any(not isinstance(arg, str) or not arg or '\0' in arg or len(arg.encode()) > 2048 for arg in command)
            or type(timeout) not in (int, float) or not 0 < timeout <= 120):
        raise ValueError('Invalid bounded processor command')
    data=json.dumps(packet,ensure_ascii=False,separators=(',', ':')).encode()
    if len(data)>524288:raise ValueError('Selected processing input exceeds byte limit')
    # Explicit operator argv only, shell=False. This is NOT a sandbox; the chosen program has normal process privileges.
    processor_env=os.environ.copy()
    for name in ('BOTCREDS_ARCHIVE_CREDENTIAL','SSHPASS'):processor_env.pop(name,None)
    process=subprocess.Popen(command,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,start_new_session=True,env=processor_env)
    selector=selectors.DefaultSelector();output=bytearray();errors=0;offset=0;deadline=time.monotonic()+timeout
    try:
        for stream,events in ((process.stdin,selectors.EVENT_WRITE),(process.stdout,selectors.EVENT_READ),(process.stderr,selectors.EVENT_READ)):
            os.set_blocking(stream.fileno(),False);selector.register(stream,events)
        while selector.get_map():
            remaining=deadline-time.monotonic()
            if remaining<=0:raise ValueError('Processor deadline exceeded')
            for key,_ in selector.select(min(remaining,0.25)):
                stream=key.fileobj
                if stream is process.stdin:
                    try:offset+=os.write(stream.fileno(),data[offset:offset+4096])
                    except BrokenPipeError:offset=len(data)
                    except BlockingIOError:continue
                    if offset==len(data):selector.unregister(stream);stream.close()
                else:
                    try:chunk=os.read(stream.fileno(),8192)
                    except BlockingIOError:continue
                    if not chunk:selector.unregister(stream);stream.close();continue
                    if stream is process.stdout:
                        output.extend(chunk)
                        if len(output)>262144:raise ValueError('Processor output exceeds byte limit')
                    else:
                        errors+=len(chunk)
                        if errors>16384:raise ValueError('Processor diagnostics exceed byte limit')
        try:code=process.wait(timeout=max(0.01,deadline-time.monotonic()))
        except subprocess.TimeoutExpired:raise ValueError('Processor deadline exceeded') from None
        if code!=0:raise ValueError('Processor failed; diagnostics are not exposed as source-safe output')
        try:return json.loads(output)
        except (json.JSONDecodeError,UnicodeDecodeError):raise ValueError('Processor must return strict bounded JSON') from None
    finally:
        selector.close()
        # On failure/deadline, kill the still-owned process group before reaping the parent.
        # Do not signal a successful, already-reaped PID which could have been reused.
        if process.returncode is None:
            try:os.killpg(process.pid,signal.SIGKILL)
            except ProcessLookupError:pass
        process.wait()
        for stream in (process.stdin,process.stdout,process.stderr):
            if not stream.closed:stream.close()


def validate_output(packet, output, normalize):
    if (not isinstance(output,dict) or set(output)!={'proposals'} or not isinstance(output['proposals'],list) or len(output['proposals'])>10):
        raise ValueError('Processor must return at most ten proposals and no tool/action fields')
    selected={}
    for item in packet['selected_evidence']:
        event=item['event'];selected[(event['source'],event['session_id'],event['event_id'])]=(event,item['content_hash'])
    records=[];ids=set()
    for raw in output['proposals']:
        record=normalize(raw)
        if record['proposal_id'] in ids:raise ValueError('Duplicate generated proposal identity')
        ids.add(record['proposal_id'])
        for ref in record['evidence']:
            original=selected.get((ref['source'],ref['session_id'],ref['event_id']))
            if (original is None or original[1]!=ref['content_hash'] or original[0]['sequence']!=ref['sequence'] or ref['quote'] not in original[0]['content']):
                raise ValueError('Generated proposal invented or widened its selected source evidence')
        records.append(record)
    return records
