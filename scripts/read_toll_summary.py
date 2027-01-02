"""Read the ticket-indexed, single-trip toll summary in a mobile screenshot."""
import io
from itertools import groupby
import json
import os
import re
import subprocess
import sys

from PIL import Image


def read_rows(fields, language):
    """Keep each field on its own line, away from table rules and adjacent numbers."""
    width = max(field.width for field in fields) + 20
    height = max(field.height for field in fields) + 10
    sheet = Image.new('L', (width, height * len(fields)), 255)
    for i, field in enumerate(fields):
        sheet.paste(field, (10, i * height + (height - field.height) // 2))
    data = io.BytesIO()
    sheet.resize((sheet.width * 3, sheet.height * 3)).save(data, 'PNG')
    result = subprocess.run(
        ['tesseract', 'stdin', 'stdout', '-l', language, '--psm', '6'],
        input=data.getvalue(), stdout=subprocess.PIPE, timeout=4, check=True,
        env={**os.environ, 'OMP_THREAD_LIMIT': '1'},
    )
    return [re.sub(r'\s+', '', line) for line in result.stdout.decode().splitlines() if line.strip()]


def read_summary(source):
    if (source.width < 700 or source.width * source.height > 8_000_000
            or getattr(source, 'n_frames', 1) != 1 or 'transparency' in source.info
            or ('A' in source.getbands() and source.getchannel('A').getextrema()[0] != 255)):
        return
    # The red channel excludes the orange navigation bar when locating horizontal rules.
    ink = source.convert('RGB').getchannel('R').point(lambda pixel: 0 if pixel < 185 else 255)
    rows = ink.resize((1, source.height), Image.BOX).tobytes()
    rules = [min(group, key=rows.__getitem__) for dark, group in
             groupby(range(source.height), key=lambda y: rows[y] < 90) if dark]
    if len(rules) < 9:
        return
    top, bottom = rules[0], rules[-1]
    # Header and footer rows are each about 1/26 of the width. Detail rows vary.
    unit = source.width / 26
    if (not 7 < top / unit < 11 or not 2 < (source.height - bottom) / unit < 5
            or any(abs((rules[i + 1] - rules[i]) / unit - 1) > .12 for i in [0, 1, 2, -4, -3, -2])):
        return
    image = source.convert('L')

    def cell(left, right, y1, y2):
        return image.crop((round(left * source.width), round(y1), round(right * source.width), round(y2)))

    # Defer colored stamps and filled remarks to inspection of the whole image.
    table = source.crop((0, top, source.width, bottom)).convert('HSV')
    if (sum(table.getchannel('S').histogram()[64:]) > 50
            or cell(.14, .93, rules[-2] + 5, bottom - 5).getextrema()[0] < 180):
        return

    title = cell(.33, .67, top - 2.9 * unit, top - 1.9 * unit)
    index = cell(.40, .60, top - 1.7 * unit, top - .9 * unit)
    trips = cell(.57, .79, rules[-4] + 4, rules[-3] - 4)
    labels = read_rows([title, index, trips], 'chi_sim')
    if (len(labels) != 3 or labels[0] != '收费公路通行费电子票据汇总单'
            or not re.search('按.据索引', labels[1]) or labels[2] != '共1段行程'):
        return

    number = cell(.134, .30, top - .8 * unit, top - .08 * unit)
    header = cell(.41, .52, top + 4, rules[1] - 4)
    total = cell(.66, .80, (rules[-3] + rules[-2]) / 2, rules[-2] - 2)
    middle = (rules[4] + rules[5]) / 2
    start = cell(.60, .678, middle - .48 * unit, middle)
    end = cell(.60, .678, middle, middle + .48 * unit)
    transaction = cell(.81, .93, rules[-4] + 4, rules[-3] - 4)
    values = read_rows([number, header, total, transaction, start, end], 'eng')
    if len(values) != 6 or not re.fullmatch(r'[0-9]{16}', values[0]):
        return
    # Permit one decimal comma only if the other two fields have decimal points.
    amounts = values[1:4]
    if (any(not re.fullmatch(r'¥(?:0|[1-9][0-9]{0,6})[.,][0-9]{2}', value) for value in amounts)
            or sum('.' in value for value in amounts) < 2):
        return
    header, total, transaction = [value[1:].replace(',', '.') for value in amounts]
    start, end = values[4:]
    if start != end or not re.fullmatch(r'[0-9]{8}', start):
        return
    return {
        'number': values[0],
        'amount': header,
        'total': total if total == transaction else None,
        'date': f'{start[:4]}-{start[4:6]}-{start[6:]}',
    }


if __name__ == '__main__':
    with Image.open(sys.argv[1], formats=['JPEG', 'PNG']) as original:
        print(json.dumps(read_summary(original)))
