from pathlib import Path
from openpyxl import load_workbook
from openpyxl.utils import get_column_letter
import json

source = Path("Дфронталка.xlsx")
if not source.exists():
    raise SystemExit("ERROR: Дфронталка.xlsx не найден в корне выбранной ветки")

wb = load_workbook(source, data_only=False)
lines = []
def out(value=""):
    lines.append(str(value))

out("KOK TEMPLATE INSPECTION")
out(f"FILE: {source.name}")
out(f"SIZE: {source.stat().st_size} bytes")
out(f"SHEETS: {wb.sheetnames}")
out(f"ACTIVE: {wb.active.title}")
out("")

for ws in wb.worksheets:
    out("=" * 90)
    out(f"SHEET: {ws.title!r}")
    out(f"DIMENSION: {ws.calculate_dimension()} | max_row={ws.max_row} | max_column={ws.max_column}")
    out(f"FREEZE_PANES: {ws.freeze_panes}")
    out(f"AUTO_FILTER: {ws.auto_filter.ref}")
    out(f"MERGED_CELLS: {list(ws.merged_cells.ranges)}")
    out("COLUMN_DIMENSIONS:")
    for key, dim in ws.column_dimensions.items():
        if dim.width or dim.hidden:
            out(f"  {key}: width={dim.width}, hidden={dim.hidden}")
    out("ROW_DIMENSIONS:")
    for key, dim in ws.row_dimensions.items():
        if dim.height or dim.hidden:
            out(f"  {key}: height={dim.height}, hidden={dim.hidden}")
    out("NONEMPTY_CELLS:")
    for row in ws.iter_rows():
        values = []
        for cell in row:
            if cell.value is not None:
                value = str(cell.value).replace("\\n", " / ")
                if len(value) > 180:
                    value = value[:177] + "..."
                values.append(
                    f"{cell.coordinate}={value!r} "
                    f"[style={cell.style_id}, numfmt={cell.number_format!r}]"
                )
        if values:
            out("  " + " | ".join(values))
    out("")

    out("STYLE_CATALOG:")
    used = sorted({c.style_id for row in ws.iter_rows() for c in row if c.value is not None})
    for style_id in used:
        st = wb._cell_styles[style_id]
        out(
            f"  style {style_id}: fontId={st.fontId}, fillId={st.fillId}, "
            f"borderId={st.borderId}, alignmentId={st.alignmentId}, "
            f"numFmtId={st.numFmtId}, xfId={st.xfId}"
        )
    out("")

    out("PRINT_SETTINGS:")
    out(f"  orientation={ws.page_setup.orientation}, paperSize={ws.page_setup.paperSize}, "
        f"fitToWidth={ws.page_setup.fitToWidth}, fitToHeight={ws.page_setup.fitToHeight}")
    out(f"  print_area={ws.print_area}, print_title_rows={ws.print_title_rows}")
    out("")

report = "\\n".join(lines)
Path("cok-template-report.txt").write_text(report, encoding="utf-8")
print(report)
