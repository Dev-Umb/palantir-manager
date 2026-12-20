"""Convert private reimbursement originals in order and verify the output page count."""
import os
from pathlib import Path
import re
import subprocess
import sys


def poppler(*args):
    result = subprocess.run(args, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                            env={**os.environ, 'LC_ALL': 'C'}, timeout=90)
    if result.returncode or b'Syntax Error' in result.stderr:
        raise ValueError('Invalid PDF')
    return result.stdout


def page_count(path):
    info = poppler('pdfinfo', path)
    pages = re.search(rb'^Pages:\s+(\d+)', info, re.M)
    if not pages or int(pages[1]) < 1 or re.search(rb'^Encrypted:\s+yes\b', info, re.M):
        raise ValueError('Unreadable or encrypted PDF')
    return int(pages[1])


def image_page(path):
    from PIL import Image, ImageOps

    try:
        with Image.open(path, formats=['JPEG', 'PNG']) as source:
            if getattr(source, 'n_frames', 1) != 1:
                raise ValueError('Multiple frames')
            source.draft('RGB', (1800, 1800))
            source.thumbnail((3508, 3508))
            image = ImageOps.exif_transpose(source)
            if 'A' in image.getbands() or 'transparency' in image.info:
                rgba = image.convert('RGBA')
                image = Image.new('RGB', rgba.size, 'white')
                image.paste(rgba, mask=rgba.getchannel('A'))
            else:
                image = image.convert('RGB')
    except (OSError, Image.DecompressionBombError) as error:
        raise ValueError('Unreadable image') from error

    result = path.with_suffix('.pdf')
    with result.open('xb') as output:
        image.save(output, 'PDF', resolution=max(image.size) * 72 / 842, quality=94, subsampling=0)
    return result


def merge(originals):
    if not originals or any(
        path.name != f'{index}{path.suffix}' or path.parent != Path('.') or
        path.suffix not in ('.pdf', '.jpg', '.png') or path.is_symlink() or not path.is_file()
        for index, path in enumerate(originals)
    ):
        raise ValueError('Expected numbered copies in the job workspace')
    if set(Path.cwd().iterdir()) != {path.absolute() for path in originals}:
        raise ValueError('Expected an isolated workspace')
    paths = []
    pages = 0
    for path in originals:
        if path.suffix == '.pdf':
            pages += page_count(path)
        else:
            path = image_page(path)
            pages += 1
        paths.append(path)

    # Keep Poppler's open file count bounded for large batches.
    level = 0
    while len(paths) > 1:
        parts = []
        for start in range(0, len(paths), 48):
            group = paths[start:start + 48]
            if len(group) == 1:
                parts.append(group[0])
                continue
            output = Path(f'part-{level}-{start}.pdf')
            poppler('pdfunite', *group, output)
            parts.append(output)
            for path in group:
                if path.name.startswith('part-'):
                    path.unlink()
        level += 1
        paths = parts

    if page_count(paths[0]) != pages:
        raise ValueError('Incomplete output')
    os.link(paths[0], 'merged.pdf')
    return pages


if __name__ == '__main__':
    try:
        print(merge([Path(name) for name in sys.argv[1:]]))
    except ValueError:
        sys.exit(os.EX_DATAERR)
