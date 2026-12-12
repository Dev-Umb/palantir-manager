import os
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch
from zipfile import ZipFile, ZIP_DEFLATED

from openpyxl import Workbook, load_workbook
from openpyxl.styles import Font, PatternFill, Border, Side, Alignment

from scripts import excel_quotation_engine as engine


def fixture(path):
    book = Workbook()
    sheet = book.active
    sheet.title = "询价"
    book.create_sheet("说明")["A1"] = "=2+2"
    for area in ("A1:AZ1 A3:A4 B3:B4 C3:C4 D3:D4 E3:F3 G3:G4 H3:Y3 AA3:AA4 AB3:AB4 "
                 "AC3:AG3 AH3:AH4 AI3:AO3 AP3:AW3 AX3:AX4 AY3:AY4 AZ3:AZ4 B18:C18 B19:C19").split():
        sheet.merge_cells(area)
    for address, value in dict(A1="合成测试", B3="设备名称", C3="规格型号", D3="单位", E3="设备数量",
                               E4="新购", F4="租赁", G3="总数量", H3="周转材", H4="国内出厂价（万元）",
                               I4="国内出厂价（万美元）", L4="采购合价（万美元）", M4="吨位（t）",
                               R4="海运（万美元）", AP3="总燃油费", AW4="金额（万美元）",
                               B18="合计（万美元）", B19="机械合计（万美元）", Z5="=1+1").items():
        sheet[address] = value
    sheet.column_dimensions["H"].width = 24
    sheet.row_dimensions[5].height = 33
    for col in "HILM":
        sheet[col+"4"].fill = PatternFill("solid", fgColor="FFFFFF00" if col == "L" else "FF92D050")
    for r in range(5, 18):
        sheet[f"B{r}"] = {5:"承台", 6:"T梁", 11:"挂篮", 16:"覆膜胶合板", 17:"木模板"}.get(r, f"钢构件{r}")
        sheet[f"D{r}"] = "m²" if r == 17 else "t"
        sheet[f"E{r}"] = 1
        sheet[f"G{r}"] = {11:2400, 16:27, 17:2200}.get(r, 3)
        for col in "HILM":
            cell = sheet[col+str(r)]
            cell.font = Font(name="Arial", bold=True)
            cell.fill = PatternFill("solid", fgColor="FFF3FFDD")
            cell.alignment = Alignment(horizontal="right")
            cell.border = Border(left=Side(style="thin"))
            cell.number_format = "0.00_);(0.00)"
    book.save(path)


class EngineTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.folder = Path(tmp.name)
        self.path = self.folder / "example.xlsx"
        self.output = self.folder / "result.xlsx"
        fixture(self.path)
        self.book = load_workbook(self.path)
        self.blueprint = engine.inspect(self.book)
        self.plan = dict(target_columns="core", fx_rate="7.10", rows=[
            dict(sheet="询价", row=r, quantity_column="G", qty=item["quantities"]["G"],
                 unit_price_cny="38" if r == 17 else "5900.05")
            for r, item in enumerate(self.blueprint["sheets"][0]["item_rows"], 5)])

    def test_inspect(self):
        s = self.blueprint["sheets"][0]
        self.assertEqual((s["max_col"], len(s["merged_ranges"]), len(s["item_rows"])), (52, 19, 13))
        self.assertEqual(s["quantity_columns"], ["E", "G"])
        self.assertEqual(s["headers"][7]["label"], "周转材 / 国内出厂价（万元）")
        self.assertEqual([s["headers"][i]["fill_rgb"] for i in [7,11]], ["FF92D050", "FFFFFF00"])
        self.assertEqual(list(s["targets"]), list("HILM"))
        self.assertEqual([i["row"] for i in s["summary_rows"]], [18, 19])
        self.assertEqual([i["row"] for i in s["item_rows"] if i["exceptional"]], [16,17])
        self.assertTrue(s["item_rows"][6]["large"])

    def test_decimal_round_before_sum_and_intermediate_fx(self):
        self.plan["rows"] = self.plan["rows"][:2]
        for row in self.plan["rows"]:
            row.update(unit_price_cny="150", qty="1")
        self.plan["fx_rate"] = "4"
        result = engine.calculate(self.blueprint, self.plan)
        self.assertEqual(result["totals"], {"cny_wan":"0.04", "usd_wan":"0.02"})
        self.assertEqual(result["rounding_difference"]["cny_wan"], "0.010")
        self.assertEqual({w["coordinate"]:w["numeric_value"] for w in result["cell_writes"]}["I18"], "0.02")

    def test_roundtrip(self):
        writes = engine.calculate(self.blueprint, self.plan)["cell_writes"]
        engine.fill(self.book, writes, self.output, self.blueprint["format_fingerprint"])
        before, after = load_workbook(self.path), load_workbook(self.output)
        self.assertEqual(engine.layout(before), engine.layout(after))
        targets = {(w["sheet"], w["coordinate"]) for w in writes}
        for sheet in before:
            for row in sheet:
                for cell in row:
                    result = after[sheet.title][cell.coordinate]
                    self.assertEqual(engine.signature(cell), engine.signature(result))
                    if (sheet.title, cell.coordinate) not in targets:
                        self.assertEqual(cell.value, result.value)
        for address in ("M17","R5","AW5","H19"):
            self.assertIsNone(after.active[address].value)
        self.assertEqual(load_workbook(self.output, data_only=True).active["H5"].value, 1.77)

    def test_cny_only_qty_and_bounds(self):
        self.plan.update(target_columns="cny", fx_rate=None)
        self.plan["rows"][0]["qty"] = "9"
        cells = [w["coordinate"] for w in engine.calculate(self.blueprint, self.plan)["cell_writes"]]
        self.assertIn("G5", cells)
        self.assertNotIn("I5", cells)
        self.plan["rows"][0]["row"] = 19
        with self.assertRaises(ValueError):
            engine.calculate(self.blueprint, self.plan)

    def test_fill_explicit_weight_in_an_empty_quantity_column(self):
        book = Workbook()
        sheet = book.active
        sheet.append(["品名", "单位", "重量（t）", "单价（元）", "合价（元）"])
        sheet.append(["挂篮", "t"])
        sheet["C2"].number_format = "0.000"
        sheet["C2"].fill = PatternFill("solid", fgColor="FF92D050")
        sheet.append(["总计", None, "=SUM(C2:C2)", None, "=SUM(E2:E2)"])
        book.save(self.path)
        book = load_workbook(self.path)
        style = engine.signature(book.active["C2"])
        blueprint = engine.inspect(book)
        self.assertEqual(blueprint["sheets"][0]["quantity_columns"], ["C"])
        row = dict(sheet=sheet.title, row=2, quantity_column="C", unit_price_cny="6200", qty="12.375")
        result = engine.calculate(blueprint, dict(target_columns="cny", rows=[row]))
        self.assertEqual(result["total_yuan"], "76725.00")
        engine.fill(book, result["cell_writes"], self.output, blueprint["format_fingerprint"])
        result_sheet = load_workbook(self.output).active
        self.assertEqual(result_sheet["C2"].value, 12.375)
        self.assertEqual(engine.signature(result_sheet["C2"]), style)
        self.assertEqual(result_sheet["E2"].value, 76725)
        self.assertEqual(result_sheet["C3"].value, "=SUM(C2:C2)")
        self.assertEqual(result_sheet["E3"].value, "=SUM(E2:E2)")

    def test_eight_decimal_quantity_stays_in_fixed_notation_for_fill(self):
        self.book.active["G5"] = None
        blueprint = engine.inspect(self.book)
        row = dict(self.plan["rows"][0], qty="0.00000001")
        result = engine.calculate(blueprint, dict(self.plan, rows=[row]))
        cells = {w["coordinate"]: w["numeric_value"] for w in result["cell_writes"]}
        self.assertEqual(cells["G5"], "0.00000001")
        engine.fill(self.book, result["cell_writes"], self.output, blueprint["format_fingerprint"])
        self.assertEqual(load_workbook(self.output).active["G5"].value, 0.00000001)

    def test_missing_quantity_requires_a_positive_value_in_a_bound_blank_cell(self):
        sheet = self.book.active
        sheet["G5"] = None
        sheet["G6"] = "=1+1"
        sheet["G7"] = "见附件"
        blueprint = engine.inspect(self.book)
        self.assertEqual(blueprint["sheets"][0]["quantity_columns"], ["E", "G"])
        row = self.plan["rows"][0]
        result = engine.calculate(blueprint, dict(self.plan, rows=[row]))
        self.assertIn("G5", [w["coordinate"] for w in result["cell_writes"]])
        for changes in [dict(qty=None), dict(qty="0"), dict(qty="-1"), dict(qty="=3"),
                        dict(quantity_column="F"), dict(quantity_column="K"), dict(row=6), dict(row=7)]:
            with self.subTest(changes=changes), self.assertRaises(ValueError):
                engine.calculate(blueprint, dict(self.plan, rows=[dict(row, **changes)]))
        del row["qty"]
        with self.assertRaises(ValueError):
            engine.calculate(blueprint, dict(self.plan, rows=[row]))

    def test_formula_injection_and_existing_formula(self):
        for address, value in [("Z5","7"), *[("H5", x+"1") for x in "=+-@\t\r"]]:
            with self.assertRaises(ValueError):
                engine.fill(self.book, [dict(sheet="询价", coordinate=address, numeric_value=value)],
                            self.output, self.blueprint["format_fingerprint"])
        self.assertFalse(self.output.exists())

    def test_drift_is_blocked(self):
        save = self.book.save
        def drift(path):
            self.book.active["H5"].number_format = "0"
            save(path)
        with patch.object(self.book, "save", drift), self.assertRaises(engine.FormatIntegrityException):
            engine.fill(self.book, engine.calculate(self.blueprint, self.plan)["cell_writes"],
                        self.output, self.blueprint["format_fingerprint"])

        self.assertFalse(self.output.exists())

    def test_untouched_formula_drift_blocks_delivery(self):
        save = self.book.save

        def drift(path):
            self.book["说明"]["A1"] = "=99"
            save(path)

        with patch.object(self.book, "save", drift), self.assertRaises(engine.FormatIntegrityException):
            engine.fill(self.book, engine.calculate(self.blueprint, self.plan)["cell_writes"],
                        self.output, self.blueprint["format_fingerprint"])

    def test_simple_yuan_template_does_not_fill_cost_or_overwrite_summary_formula(self):
        book = Workbook()
        sheet = book.active
        sheet.append(["品名", "单位", "数量", "单价（元）", "合价（元）", "金额（海运）"])
        sheet.append(["板材","张",3])
        sheet.append(["总计",None,None,None,"=SUM(E2:E2)"])
        blueprint = engine.inspect(book)
        result = engine.calculate(blueprint, {"target_columns":"cny", "rows":[
            dict(sheet=sheet.title, row=2, quantity_column="C", unit_price_cny="12.33", qty="3")]})
        self.assertEqual(result["total_yuan"],"36.99")
        self.assertEqual([w["coordinate"] for w in result["cell_writes"]], ["D2", "E2"])
        engine.fill(book, result["cell_writes"], self.output, blueprint["format_fingerprint"])
        self.assertEqual(load_workbook(self.output).active["E3"].value, "=SUM(E2:E2)")

    def test_archive_limits(self):
        with ZipFile(self.path, "w", ZIP_DEFLATED) as archive:
            for i in range(2001):
                archive.writestr(str(i), "")
        with self.assertRaises(ValueError):
            engine.validate_package(self.path)
        with ZipFile(self.path, "w", ZIP_DEFLATED) as archive:
            for i in range(101):
                archive.writestr(str(i), b"0"*1048576)
        with self.assertRaises(ValueError):
            engine.validate_package(self.path)

    def test_legacy_conversion(self):
        binary = os.getenv("QUOTATION_SOFFICE_BIN", "soffice")
        subprocess.run([binary, "-env:UserInstallation="+(self.folder/"test").as_uri(), "--headless",
                        "--convert-to", "xls", "--outdir", str(self.folder), str(self.path)],
                       check=True, timeout=30, stdout=subprocess.DEVNULL)
        def convert():
            with tempfile.TemporaryDirectory() as folder:
                return engine.load_template(self.path.with_suffix(".xls"), folder, binary)
        blueprint = engine.inspect(convert())
        writes = engine.calculate(blueprint, self.plan)["cell_writes"]
        engine.fill(convert(), writes, self.output, blueprint["format_fingerprint"])
        self.assertEqual(load_workbook(self.output).active["H5"].value, 1.77)
