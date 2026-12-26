"""Convert private reimbursement originals in order and verify the output page count."""
import os
from pathlib import Path
import re
import subprocess
import sys


def reconstructed_index(errors):
    # Some tickets have a stale object index that Poppler successfully reconstructs.
    return (b'Invalid XRef entry' in errors and b'try to reconstruct' in errors
            and all(re.fullmatch(rb'Syntax Error: Invalid XRef entry \d+|'
                                 rb'Internal Error: xref num \d+ not found but needed, try to reconstruct',
                                 line) for line in errors.splitlines()))


def run_poppler(*args, recover_xref=False):
    result = subprocess.run(args, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                            env={**os.environ, 'LC_ALL': 'C'}, timeout=90)
    if result.returncode:
        raise ValueError('Invalid PDF')
    if b'Syntax Error' in result.stderr or b'Internal Error' in result.stderr:
        if not recover_xref or not reconstructed_index(result.stderr):
            raise ValueError('Invalid PDF')
    return result


def poppler(*args):
    return run_poppler(*args).stdout


def pdf_details(info):
    pages = re.search(rb'^Pages:\s+(\d+)', info, re.M)
    if not pages or int(pages[1]) < 1 or re.search(rb'^Encrypted:\s+yes\b', info, re.M):
        raise ValueError('Unreadable or encrypted PDF')
    return int(pages[1]), bool(re.search(rb'^Form:\s+AcroForm\b', info, re.M))


def verify_reconstructed_merge(paths, merged, counts, reconstructed):
    # pdfunite reports errors for the entire group. Check neighbouring pages too.
    page = 0
    for path in paths:
        recover = path in reconstructed
        for source_page in range(1, counts.get(path, 1) + 1):
            page += 1
            source = ('-f', str(source_page), '-l', str(source_page), path)
            target = ('-f', str(page), '-l', str(page), merged)
            text = run_poppler('pdftotext', *source, '-', recover_xref=recover).stdout
            if (recover and not text.strip()) or text != poppler('pdftotext', *target, '-'):
                raise ValueError('Index rebuild changed page text')
            render = ('pdftoppm', '-singlefile', '-scale-to', '1100')
            pixels = run_poppler(*render, *source, recover_xref=recover).stdout
            if not pixels or pixels != poppler(*render, *target):
                raise ValueError('Index rebuild changed page appearance')


def image_page(path, page_size=None):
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

    if page_size:
        width, height = page_size
        if (image.width > image.height) != (width > height):
            width, height = height, width
        dpi = (image.width * 72 / width, image.height * 72 / height)
    else:
        dpi = (max(image.size) * 72 / 842,) * 2

    result = path.with_suffix('.pdf')
    with result.open('xb') as output:
        image.save(output, 'PDF', dpi=dpi, quality=94, subsampling=0)
    return result


def form_pages(path, count):
    # Display rendering includes visible fields that the form's print settings may omit.
    info = poppler('pdfinfo', '-f', '1', '-l', str(count), path)
    dimensions = re.findall(rb'^Page\s+(\d+) size:\s+([\d.]+) x ([\d.]+) pts', info, re.M)
    if len(dimensions) != count:
        raise ValueError('Missing form page dimensions')
    for page, (number, width, height) in enumerate(dimensions, 1):
        page_size = (float(width), float(height))
        if int(number) != page or min(page_size) <= 0:
            raise ValueError('Invalid form page dimensions')
        prefix = f'form-{path.stem}-{page}'
        poppler('pdftoppm', '-f', str(page), '-l', str(page), '-singlefile',
                '-cropbox', '-scale-to', '3508', '-png', path, prefix)
        image = Path(prefix + '.png')
        yield image_page(image, page_size)
        image.unlink()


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
    forms = {}
    reconstructed = set()
    counts = {}
    pages = 0
    for path in originals:
        if path.suffix == '.pdf':
            result = run_poppler('pdfinfo', path, recover_xref=True)
            count, form = pdf_details(result.stdout)
            pages += count
            counts[path] = count
            if reconstructed_index(result.stderr):
                if count != 1 or not form:
                    raise ValueError('Unverified source index')
                reconstructed.add(path)
            elif form:
                forms[path] = count
        else:
            path = image_page(path)
            pages += 1
        paths.append(path)

    try:
        merged = combine(paths, pages, reconstructed)
    except ValueError:
        if len(paths) == 1 or not forms:
            raise
        # Valid forms can have conflicting field or font references after pdfunite.
        for part in Path('.').glob('part-*.pdf'):
            part.unlink()
        retry = []
        for path in paths:
            if path in forms:
                retry.extend(form_pages(path, forms[path]))
            else:
                retry.append(path)
        paths = retry
        merged = combine(paths, pages, reconstructed)

    if reconstructed:
        verify_reconstructed_merge(paths, merged, counts, reconstructed)
        if len(originals) == 1:
            merged = originals[0]
    os.link(merged, 'merged.pdf')
    return pages


def combine(paths, pages, reconstructed):
    if len(paths) == 1 and reconstructed:
        output = Path('part-0-0.pdf')
        run_poppler('pdfunite', paths[0], output, recover_xref=True)
        paths = [output]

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
            if reconstructed.intersection(group):
                run_poppler('pdfunite', *group, output, recover_xref=True)
            else:
                poppler('pdfunite', *group, output)
            parts.append(output)
            for path in group:
                if path.name.startswith('part-'):
                    path.unlink()
        level += 1
        paths = parts

    if pdf_details(poppler('pdfinfo', paths[0]))[0] != pages:
        raise ValueError('Incomplete output')
    return paths[0]


if __name__ == '__main__':
    try:
        print(merge([Path(name) for name in sys.argv[1:]]))
    except ValueError:
        sys.exit(os.EX_DATAERR)
