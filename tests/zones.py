# What Python's zoneinfo says about every zone of this system, for tests/parts/zones.php. The changes of a zone come from inside of its
# version in Python, as nothing else tells them. All answers come from the other one, which is C.
#
# python3 zones.py SEED FOLDER writes FOLDER/questions and FOLDER/answers, a line for each. FOLDER/made has zones that no place has, with
# rules that are written in other ways, and the same two files about them.
import io
import os
import random
import sys
from datetime import datetime, timedelta, timezone
from zoneinfo import ZoneInfo, available_timezones, reset_tzpath
from zoneinfo._zoneinfo import ZoneInfo as Inside

reset_tzpath(['/usr/share/zoneinfo'])
random.seed(int(sys.argv[1]))
START = datetime(1970, 1, 1)
START_UTC = datetime(1970, 1, 1, tzinfo=timezone.utc)
# Years 2 to 9998, as Python has no others and a zone goes over their ends.
FIRST, LAST = -62100000000, 253370000000


def at(year):
    return int((datetime(year, 1, 1) - START).total_seconds())


def offset(zone, moment):
    return int((START_UTC + timedelta(seconds=moment)).astimezone(zone).utcoffset().total_seconds())


def local(zone, seconds, changes):
    date = START + timedelta(seconds=seconds)
    found = []
    for fold in (0, 1):
        moment = seconds - int(date.replace(tzinfo=zone, fold=fold).utcoffset().total_seconds())
        if moment not in found and moment + offset(zone, moment) == seconds:
            found.append(moment)
    if found:
        return ' '.join(map(str, sorted(found)))
    for change in changes:
        after = offset(zone, change)
        if change + offset(zone, change - 1) <= seconds < change + after:
            return f'never {change} {change + after}'
    raise Exception(f'{zone} never shows {seconds}, and nobody knows why')


def ask(name, zone, inside, questions, answers):
    changes = set(inside._trans_utc)
    if hasattr(inside._tz_after, 'transitions'):
        for year in [*range(2036, 2041), 2400, 9000]:
            begins, ends = inside._tz_after.transitions(year)
            changes.add(int(begins - inside._tz_after.std.utcoff.total_seconds()))
            changes.add(int(ends - inside._tz_after.dst.utcoff.total_seconds()))
    changes = sorted(one for one in changes if FIRST < one < LAST)
    moments = [one + more for one in changes for more in (-1, 0, 1)]
    moments += [random.randint(at(1970), at(2040)) for _ in range(200)]
    moments += [random.randint(at(1800), at(1901)) for _ in range(20)]
    moments += [random.randint(at(2037), at(2500)) for _ in range(40)]
    moments += [random.randint(FIRST, LAST) for _ in range(20)]
    print('zone', name, file=questions)
    print('zone', name, file=answers)
    for moment in moments:
        print('offset', moment, file=questions)
        print(offset(zone, moment), file=answers)
    locals = set()
    for change in changes:
        before, after = change + offset(zone, change - 1), change + offset(zone, change)
        for one in (before, after, (before + after) // 2, random.randint(change - 100000, change + 100000)):
            locals.update((one - 1, one, one + 1))
    for seconds in sorted(locals):
        # Only those near it can have it, and there are up to 200.
        near = [one for one in changes if abs(one - seconds) < 200000]
        print('local', seconds, file=questions)
        print(local(zone, seconds, near), file=answers)


def day(months):
    # Not the third way, `60`: Python takes the day before, and Linux the one that POSIX says.
    month = random.choice(months)
    one = random.choice([f'M{month}.{random.randint(1, 5)}.{random.randint(0, 6)}', f'J{month * 30}'])
    return one + random.choice(['', '', '/0', '/24', '/-50', '/167', '/3:30', '/1:02:03'])


def file_of(changes, offsets, rule):
    """A file with only the half that counts. Each change goes on to the next offset, and the last one to the last."""
    def half(changes, size):
        return (b'TZif3' + bytes_of(0, 15) + b''.join(bytes_of(one, 4) for one in (0, 0, 0, len(changes), len(offsets), 4))
                + b''.join(one.to_bytes(size, 'big', signed=True) for one in changes) + bytes([(i + 1) % len(offsets) for i in range(len(changes) - 1)] + [len(offsets) - 1] * min(1, len(changes)))
                + b''.join(one.to_bytes(4, 'big', signed=True) + b'\0\0' for one in offsets) + b'ABC\0')

    def bytes_of(number, size):
        return number.to_bytes(size, 'big')
    return half([], 4) + half(changes, 8) + f'\n{rule}\n'.encode()


folder = sys.argv[2]
with open(f'{folder}/questions', 'w') as questions, open(f'{folder}/answers', 'w') as answers:
    for name in sorted(available_timezones()):
        ask(name, ZoneInfo(name), Inside(name), questions, answers)

os.mkdir(f'{folder}/made')
with open(f'{folder}/made/questions', 'w') as questions, open(f'{folder}/made/answers', 'w') as answers:
    for i in range(100):
        usual = random.choice(['ABC5', 'ABC-1', '<+0530>-5:30', '<-12>+12', 'ABC-13:45:10', 'ABC0'])
        other = random.choice(['DEF', '<+99>', 'DEF-2', 'DEF3:30', '<-04>4'])
        months = [[2, 3, 4], [8, 9, 10]]
        random.shuffle(months)
        rule = random.choice(['', usual] + [f'{usual}{other},{day(months[0])},{day(months[1])}'] * 6)
        # All before 1970, far from what the rule does.
        changes = [-2000000000 + n * 100000000 + random.randint(0, 40000000) for n in range(random.choice([0, 1, 2, 9]))]
        offsets = [random.randint(-90000, 90000) // 7 for _ in range(random.randint(1, 4))]
        if not changes:
            offsets = offsets[:1]
        elif rule:
            # What the last one changes to is what the rule says then, as in any real file. Python is of two minds else.
            offsets.append(offset(ZoneInfo.from_file(io.BytesIO(file_of([], [0], rule))), changes[-1]))
        data = file_of(changes, offsets, rule)
        with open(f'{folder}/made/Zone{i}', 'wb') as file:
            file.write(data)
        ask(f'Zone{i}', ZoneInfo.from_file(io.BytesIO(data)), Inside.from_file(io.BytesIO(data)), questions, answers)
