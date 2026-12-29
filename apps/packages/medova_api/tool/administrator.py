"""Makes the first administrator of a local server, or resets the one with this phone, for contract.sh.

The two commands take their answers only from a terminal, so this gives them one. The answers come from the environment,
MEDOVA_PHONE and MEDOVA_PASSWORD, and are thrown away with the test.
"""

import os
import pty
import select
import sys
import time

phone, password = os.environ.pop("MEDOVA_PHONE"), os.environ.pop("MEDOVA_PASSWORD")


def run(command, answers):
    process, terminal = pty.fork()
    if process == 0:
        os.execvp("php", ["php", "artisan", command])
    output = b""
    deadline = time.time() + 60
    while time.time() < deadline:
        ready, _, _ = select.select([terminal], [], [], 0.7)
        if ready:
            try:
                data = os.read(terminal, 4096)
            except OSError:  # The command has ended.
                break
            if not data:
                break
            output += data
        elif answers:  # It is quiet, so it waits for an answer.
            os.write(terminal, answers.pop(0).encode() + b"\n")
    else:
        os.kill(process, 15)
    return os.waitstatus_to_exitcode(os.waitpid(process, 0)[1]), output.decode(errors="replace")


status, made = run("medova:create-administrator", [phone, phone, "", password, password])
if status != 0:
    status, reset = run("medova:restore-administrator", [phone, password, password])
    if status != 0:
        sys.exit(f"{made}\n{reset}")
