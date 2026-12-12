"""Private Excel quotation worker. Files stay in the caller's temporary workspace."""
import argparse
from collections import Counter
from copy import copy
from decimal import Decimal, ROUND_HALF_UP, getcontext
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
from zipfile import ZipFile

from openpyxl import load_workbook
from openpyxl.utils import get_column_letter as letter
from openpyxl.utils.cell import range_boundaries

getcontext().prec = 50
CENT = Decimal("0.01")
MAX_FILE = 20 * 1024 * 1024
MAX_EXPANDED = 100 * 1024 * 1024


class FormatIntegrityException(ValueError):
    pass


def validate_package(path):
    with path.open("rb") as stream:
        if stream.read(4) != b"PK\x03\x04":
            raise ValueError("Excel 文件签名不正确")
    with ZipFile(path) as archive:
        entries = archive.infolist()
        if len(entries) > 2000 or sum(e.file_size for e in entries) > MAX_EXPANDED:
            raise ValueError("工作簿解压后超过限制")
        if len(set(archive.namelist())) != len(entries):
            raise ValueError("工作簿包含重复部件")
        budget = 0
        for entry in entries:
            if entry.filename.lower().endswith("vbaproject.bin") or entry.flag_bits & 1:
                raise ValueError("不支持宏或加密文件")
            if not entry.filename.startswith("xl/worksheets/") or not entry.filename.endswith(".xml"):
                continue
            xml = archive.read(entry)
            budget += len(re.findall(rb"<(?:\w+:)?c\b", xml))
            for ref in re.findall(rb'<(?:\w+:)?mergeCell\b[^>]*\bref=["\']([^"\']+)', xml):
                x, y, right, bottom = range_boundaries(ref.decode())
                budget += (right - x + 1) * (bottom - y + 1)
            if budget > 500000:
                raise ValueError("表格单元格过多")


def load_template(path, directory, soffice):
    path = Path(path).resolve()
    if path.stat().st_size > MAX_FILE or path.suffix.lower() not in (".xls", ".xlsx"):
        raise ValueError("仅支持 20 MB 以内的 Excel 模板")
    if path.suffix.lower() == ".xls":
        with path.open("rb") as stream:
            if stream.read(8) != bytes.fromhex("D0CF11E0A1B11AE1"):
                raise ValueError("旧版 Excel 签名不正确")
        profile = (Path(directory) / "profile").as_uri()
        subprocess.run([soffice, "-env:UserInstallation=" + profile, "--headless", "--norestore",
                        "--convert-to", "xlsx", "--outdir", directory, str(path)],
                       check=True, timeout=30, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
        path = Path(directory) / (path.stem + ".xlsx")
    validate_package(path)
    return load_workbook(path, keep_vba=False, rich_text=True)


def signature(cell):
    # An absent cell inherits workbook style 0, which may be non-empty after xls import.
    if not cell.has_style:
        cell = copy(cell)
        cell._style = copy(cell.parent.parent._cell_styles[0])
    return (copy(cell.font), copy(cell.fill), copy(cell.border), copy(cell.alignment), cell.number_format)


def layout(book):
    return [(s.title, sorted(str(r) for r in s.merged_cells.ranges),
             {k: v.width for k, v in s.column_dimensions.items()},
             {k: v.height for k, v in s.row_dimensions.items()},
             s.sheet_format.defaultRowHeight, s.sheet_format.defaultColWidth) for s in book]


def untouched_values(book, excluded):
    digest = hashlib.sha256()
    for sheet in book:
        for _, cell in sorted(sheet._cells.items()):
            if cell.value is None or (sheet.title, cell.coordinate) in excluded:
                continue
            value = cell.value
            if cell.data_type == "n":
                value = Decimal(str(value)).normalize()
            elif cell.data_type == "f" and not isinstance(value, str):
                value = vars(value)
            digest.update(repr((sheet.title, cell.coordinate, cell.data_type, str(value))).encode())
    return digest.digest()


def fingerprint(book):
    digest = hashlib.sha256(repr(layout(book)).encode())
    styles = {}
    for sheet in book:
        digest.update(sheet.title.encode())
        for pos, cell in sorted(sheet._cells.items()):
            if cell.has_style or cell.value is not None:
                if cell.style_id not in styles:
                    styles[cell.style_id] = hashlib.sha256(repr(signature(cell)).encode()).digest()
                digest.update(str(pos).encode() + styles[cell.style_id])
    return digest.hexdigest()


def clean(value):
    return "" if value is None else re.sub(r"\s+", "", str(value))[:300]


def target(label):
    if re.search("海运|关税|运费|保险|税费|清关|租赁|港杂|燃油|操作手|FOB|CIF", label):
        return None
    if re.fullmatch(r"吨位[(（][t吨][)）]", label, re.I):
        return "ton"
    if re.fullmatch(r"(含税)?单价([(（]元[^)）]*[)）])?", label):
        return "price"
    if not re.fullmatch(r"(国内出厂价|出厂价|采购合价|合价|总价|金额|报价金额|总金额|合计)(?:[(（]?(?:人民币)?(?:万元|万美元|元|美元|USD)[)）]?)?", label):
        return None
    if "万美元" in label:
        return "usd_wan"
    if "万元" in label:
        return "cny_wan"
    if "美元" in label or "USD" in label:
        return "usd"
    return "cny"


def inspect_sheet(sheet):
    width, height = sheet.max_column, sheet.max_row
    if width * height > 2000000 or width > 1000 or height > 100000:
        raise ValueError("工作表范围过大")
    info = dict(name=sheet.title, dimensions=sheet.dimensions, max_row=height, max_col=width,
                merged_ranges=sorted(str(r) for r in sheet.merged_cells.ranges),
                title_rows=[], headers=[], item_rows=[], summary_rows=[], anomalies=[],
                quantity_columns=[], targets={})
    cells = sheet._cells

    def value(r, c):
        cell = cells.get((r, c))
        return clean(cell.value) if cell else ""

    start = None
    for r in range(1, min(height, 60) + 1):
        labels = {c: value(r, c) for c in range(1, width + 1)}
        name = next((c for c, v in labels.items() if re.search("名称|品名|^材料$|^项目$", v)), None)
        unit = next((c for c, v in labels.items() if re.match("^(计量|计价)?单位", v)), None)
        if name and unit:
            start = r
            break
        info["title_rows"].extend(f"{letter(c)}{r}: {v}" for c, v in labels.items() if v)
    if not start:
        return info
    spec = next((c for c, v in labels.items() if "规格" in v or "型号" in v), 0)
    end = max([start] + [m.max_row for m in sheet.merged_cells.ranges
                         if m.min_row == start and m.min_col in (name, unit)])
    if end == start and not value(end + 1, name) and any(value(end + 1, c) for c in labels):
        end += 1
    if end - start > 10:
        raise ValueError("无法解析表头")
    anchors = {(r, c): cells.get((m.min_row, m.min_col)) for m in sheet.merged_cells.ranges
               if start <= m.min_row <= end for r, c in m.cells if r <= end}
    for c in labels:
        column = letter(c)
        parts, color = [], None
        for r in range(start, end + 1):
            cell = anchors.get((r, c)) or cells.get((r, c))
            if cell and cell.value is not None:
                text = clean(cell.value)
                if text not in parts:
                    parts.append(text)
                if cell.fill.patternType and cell.fill.fgColor.type == "rgb":
                    color = cell.fill.fgColor.rgb
        title = " / ".join(parts)
        first = cells.get((end + 1, c))
        info["headers"].append(dict(column=column, label=title, fill_rgb=color,
                                    number_format=first.number_format if first else "General"))
        if re.search("数量|重量|新购|用量|工程量|^总量", title):
            info["quantity_columns"].append(column)
        elif parts and not re.search("燃油|操作手|固定费用|运费|关税|保险", title) and (kind := target(parts[-1])):
            info["targets"][column] = kind

    for r in range(end + 1, height + 1):
        occupied = {letter(c): cells[r, c] for c in labels if (r, c) in cells and cells[r, c].value is not None}
        summary = next((clean(x.value) for x in occupied.values() if x.column <= max(name, unit)
                        and re.search(r"合计|总计|小计|^total\b", clean(x.value), re.I)), None)
        formulas = [x.coordinate for x in occupied.values() if x.data_type == "f"]
        if summary:
            info["summary_rows"].append(dict(row=r, label=summary, formulas=formulas))
            continue
        if not value(r, name) or not value(r, unit):
            continue
        quantities = {k: str(occupied[k].value) for k in info["quantity_columns"]
                      if k in occupied and occupied[k].data_type == "n"}
        info["item_rows"].append(dict(row=r, name=value(r, name), spec=value(r, spec),
                                      unit=value(r, unit), quantities=quantities,
                                      non_empty=list(occupied), formulas=formulas))
    items = info["item_rows"]
    candidates = info["quantity_columns"]
    populated = [k for k in candidates if any(k in i["quantities"] for i in items)]
    info["quantity_columns"] = populated or [k for k in candidates if any(k not in i["non_empty"] for i in items)]
    issues = info["anomalies"]
    if len(info["quantity_columns"]) > 1:
        issues.append("存在多个数量列 " + " / ".join(info["quantity_columns"]))
    if any(re.search("美元|USD|EUR|欧元", h["label"]) for h in info["headers"]):
        issues.append("存在外币列，请确认结算汇率")
    if items:
        dominant = Counter(i["unit"] for i in items).most_common(1)[0][0]
        for item in items:
            item["exceptional"] = item["unit"] != dominant or bool(re.search("胶合板|木模板|木材|多层板|覆膜板", item["name"]))
            if item["exceptional"]:
                issues.append(f'第 {item["row"]} 行 {item["name"]}（{item["unit"]}）请单独核价')
            item["large"] = any(Decimal(q) >= 1000 for q in item["quantities"].values())
            if item["large"]:
                issues.append(f'第 {item["row"]} 行 {item["name"]} 数量较大，请复核')
    return info


def inspect(book):
    return {"sheets": [inspect_sheet(sheet) for sheet in book], "format_fingerprint": fingerprint(book)}


def number(value):
    if not re.fullmatch(r"\d{1,12}(?:\.\d{1,8})?", str(value)) or Decimal(str(value)) <= 0:
        raise ValueError("请输入有效的正数")
    return Decimal(str(value))


def money(value):
    return value.quantize(CENT, rounding=ROUND_HALF_UP)


def calculate(blueprint, plan):
    mode = plan["target_columns"]
    if mode not in ("core", "cny"):
        raise ValueError("填写范围无效")
    rate = number(plan["fx_rate"]) if plan.get("fx_rate") else None
    rows, writes, used = [], [], set()
    target_labels = []
    total_yuan = Decimal("0.00")
    totals = dict(cny_wan=Decimal("0.00"), usd_wan=Decimal("0.00"))
    raw = dict.fromkeys(totals, Decimal(0))
    for sheet in blueprint["sheets"]:
        name = sheet["name"]
        inputs = [i for i in plan["rows"] if i["sheet"] == name]
        if not inputs:
            continue
        items = {i["row"]: i for i in sheet["item_rows"]}
        targets = {c: k for c, k in sheet["targets"].items() if mode == "core" or not k.startswith("usd")}
        if not set(targets.values()) - {"ton"}:
            raise ValueError("未识别到可填报的金额列")
        if not rate and any(k.startswith("usd") for k in targets.values()):
            raise ValueError("请确认美元汇率")
        target_labels.append(name + " · " + " / ".join(targets))
        sums = Counter()
        summary = next((s for s in sheet["summary_rows"] if s["row"] > max(items)
                        and re.match(r"^(?:合计|总计|total)", s["label"], re.I)), None)

        def write(column, row, value, formulas):
            coordinate = column + str(row)
            if coordinate in formulas:
                raise ValueError(f"{coordinate} 已有公式，不能覆盖")
            numeric = format(value, "f")
            writes.append(dict(sheet=name, coordinate=coordinate, numeric_value=numeric, display_text=numeric))

        for entry in inputs:
            r = entry["row"]
            col = entry["quantity_column"]
            if r not in items or (name, r) in used or col not in sheet["quantity_columns"]:
                raise ValueError("明细行或数量列不在模板范围内")
            used.add((name, r))
            item = items[r]
            if col not in item["quantities"] and col in item["non_empty"]:
                raise ValueError(f"{col}{r} 已有非数值内容，不能覆盖")
            original = number(item["quantities"][col]) if col in item["quantities"] else None
            qty = number(entry.get("qty", original))
            price = number(entry["unit_price_cny"])
            amount = qty * price
            total_yuan += money(amount)
            cny = money(amount / 10000)
            usd = money(cny / rate) if rate else None
            totals["cny_wan"] += cny
            raw["cny_wan"] += amount / 10000
            if rate:
                totals["usd_wan"] += usd
                raw["usd_wan"] += amount / 10000 / rate
            values = dict(cny_wan=cny, usd_wan=usd, cny=money(amount), price=price,
                          usd=money(amount / rate) if rate else None,
                          ton=qty if item["unit"].lower() in ("t", "吨") else None)
            if qty != original:
                write(col, r, qty, item["formulas"])
            for column, kind in targets.items():
                value = values[kind]
                if value is not None:
                    write(column, r, value, item["formulas"])
                    if kind != "price":
                        sums[column] += value
            rows.append(dict(**entry, name=item["name"], spec=item["spec"], unit=item["unit"],
                             cny_wan=str(cny), usd_wan=str(usd) if rate else None,
                             amount_cny=str(money(amount)), warning=item["large"] or amount >= 10000000))
        if summary:
            for column, value in sums.items():
                if column + str(summary["row"]) not in summary["formulas"]:
                    write(column, summary["row"], value, summary["formulas"])
    if len(used) != len(plan["rows"]) or not writes:
        raise ValueError("请检查工作表和报价明细")
    return dict(calculated_rows=rows, cell_writes=writes, rounding_mode="ROUND_HALF_UP",
                target_labels=target_labels, total_yuan=str(total_yuan),
                totals={k: str(v) if rate or k == "cny_wan" else None for k, v in totals.items()},
                rounding_difference={k: str(v - raw[k]) for k, v in totals.items()})


def fill(book, writes, output, expected):
    if not writes or fingerprint(book) != expected:
        raise FormatIntegrityException("原始工作簿指纹不匹配")
    before = layout(book)
    checks = {}
    untouched = untouched_values(book, {(w["sheet"], w["coordinate"]) for w in writes})
    for write in writes:
        sheet, address = write["sheet"], write["coordinate"]
        if not re.fullmatch(r"[A-Z]{1,3}[1-9]\d{0,6}", address):
            raise ValueError("无效坐标")
        cell = book[sheet][address]
        text = str(write["numeric_value"])
        if cell.data_type == "f" or not re.fullmatch(r"\d+(?:\.\d+)?", text):
            raise ValueError("禁止覆盖公式或写入非数值")
        value = Decimal(text)
        if len(value.normalize().as_tuple().digits) > 15 or (sheet, address) in checks:
            raise ValueError("数值超过 Excel 精度或存在重复写入")
        checks[sheet, address] = (signature(cell), value)
        cell.value = value
    with tempfile.TemporaryDirectory(dir=Path(output).parent) as directory:
        staged = Path(directory) / "verified.xlsx"
        book.save(staged)
        result = load_workbook(staged, rich_text=True)
        if layout(result) != before:
            raise FormatIntegrityException("工作表、合并区或行列尺寸发生变化")
        if untouched != untouched_values(result, checks):
            raise FormatIntegrityException("非目标单元格或原公式发生变化")
        for (sheet, address), (style, value) in checks.items():
            cell = result[sheet][address]
            if signature(cell) != style or cell.data_type != "n" or Decimal(str(cell.value)) != value:
                raise FormatIntegrityException(f"{address} 格式或数值发生变化")
        staged.replace(output)
    return dict(format_verified=True, written_cells=len(writes), merged_count=sum(len(x[1]) for x in before))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("action", choices=["inspect", "calculate", "fill"])
    parser.add_argument("--template")
    parser.add_argument("--output")
    parser.add_argument("--soffice", default="soffice")
    args = parser.parse_args()
    payload = json.load(sys.stdin) if args.action != "inspect" else {}
    if args.action == "calculate":
        return calculate(payload["workbook_blueprint"], payload["fill_plan"])
    with tempfile.TemporaryDirectory() as directory:
        book = load_template(args.template, directory, args.soffice)
        if args.action == "inspect":
            return inspect(book)
        return fill(book, payload["cell_writes"], args.output, payload["format_fingerprint"])


if __name__ == "__main__":
    try:
        print(json.dumps(main(), ensure_ascii=False))
    except Exception as error:
        message = str(error) if type(error) in (FormatIntegrityException, ValueError) else "无法处理工作簿，请检查文件格式和目标单元格"
        print(json.dumps({"error": message, "type": type(error).__name__}, ensure_ascii=False))
        sys.exit(1)
