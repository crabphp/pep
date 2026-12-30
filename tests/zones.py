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


# 400 years, after which the calendar is the same again.
ERA = 12622780800
FAR = 730000000 * ERA


def far(name, zone, questions, answers):
    """Any moment and any date of an int, with whole numbers of any size. Beyond the years of Python the last rule or the first offset counts."""
    def near(seconds):
        if FIRST + 200000 < seconds < LAST - 200000:
            return seconds, 0
        # The years 3000 to 3399 for all that come after, and as they are for those before, where nothing changes any more.
        if seconds > 0:
            there = at(3000) + (seconds - at(3000)) % ERA
            return there, seconds - there
        return FIRST + 200000, seconds - FIRST - 200000

    ends = [side * (end - more) for side in (-1, 1) for end in (2**63 - 1, FAR) for more in (0, 1, 90000, 100000, 3000000, 40000000)]
    print('zone', name, file=questions)
    print('zone', name, file=answers)
    for moment in ends + [-2**63] + [random.randint(-2**63, 2**63 - 1) >> random.randint(0, 40) for _ in range(100)]:
        print('offset', moment, file=questions)
        print(offset(zone, near(moment)[0]), file=answers)
    # Day by day, and then each half hour of those days that have one.
    days = [one for one in range(at(3000) - 3 * 86400, at(3401), 86400) if offset(zone, one) != offset(zone, one + 86400)]
    changes = [one for day in days for one in range(day + 1800, day + 86401, 1800) if offset(zone, one) != offset(zone, one - 1800)]

    def ask_date(date):
        year, month, day, hour, minute, second = date
        months = year * 12 + month - 1
        era = months // 4800
        start = datetime(2000 + months % 4800 // 12, months % 12 + 1, 1) - START
        seconds = start.days * 86400 + (era - 5) * ERA + (day - 1) * 86400 + hour * 3600 + minute * 60 + second
        print('date', *date, file=questions)
        if abs(seconds) > FAR:
            return print('no moment', file=answers)
        there, more = near(seconds)
        found = local(zone, there, [one for one in changes if abs(one - there) < 200000] if more else inside_changes(name))
        print(' '.join(word if word == 'never' else str(int(word) + more) for word in found.split()), file=answers)

    for year in (292277026596, -292277022657, 292000001969, -291999998031, 292277026597, 2**63 - 1, -2**63):
        for month in range(0, 14):
            ask_date((year, month, 1, 0, 0, 0))
    for _ in range(300):
        # All of an int, and what makes up for it in another field, so that the sum is any time after all.
        ask_date([random.randint(-2**63, 2**63 - 1) >> random.randint(0, 63) for _ in range(6)])
        eras = random.randint(-730000000, 730000000) + random.randint(-2**20, 2**20)
        more = random.randint(-10**9, 10**9)
        ask_date((400 * (eras - more) + random.randint(1600, 2400), random.randint(-50, 50), 146097 * more + random.randint(-50, 50), random.randint(-50, 50), 0, 0))
    ask_date((2026, 13, -5000000000, 0, 0, 0))
    # The last ones that have a moment, and the first that have none.
    for seconds in (FAR, FAR + 1, -FAR, -FAR - 1):
        ask_date((1970, 1, 1, 0, 0, seconds))
    # Around the changes of a year far away, as they are what is hard.
    for change in changes[:8]:
        for more in (-3600, 0, 1800, 3599, 3600, 5400, 7200):
            ask_date((1970 + 400 * random.randint(1, 729999000), 1, 1, 0, 0, change + offset(zone, change - 1) + more))


def inside_changes(name):
    return sorted(Inside(name)._trans_utc)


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
    for name in ('UTC', 'Asia/Tokyo', 'Europe/Amsterdam', 'America/New_York', 'Australia/Sydney', 'Australia/Lord_Howe', 'Europe/Dublin'):
        far(name, ZoneInfo(name), questions, answers)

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
