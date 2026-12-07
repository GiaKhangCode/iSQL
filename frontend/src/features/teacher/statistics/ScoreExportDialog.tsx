import { useEffect, useMemo, useState } from "react";
import { FileSpreadsheet } from "lucide-react";
import { teacherService, type ScoreExport, type ScoreExportOptions } from "@/shared/api/teacherService";
import { Dialog } from "@/shared/ui/ui";
import { Select } from "@/shared/ui/Select";
import { notify } from "@/shared/ui/notify";
import { downloadXlsx, type XlsxCell } from "@/shared/lib/xlsx/writeXlsx";

/**
 * Xuất bảng điểm ra Excel: chọn một lớp, tick các bài tập / ca thi của lớp đó, tải file .xlsx.
 * Điểm do server tính (thang 10, xem ScoreExportService); file được dựng ngay trên trình duyệt.
 */
export function ScoreExportButton() {
  const [open, setOpen] = useState(false);
  return <>
    <button type="button" className="button statistics-export-button" onClick={() => setOpen(true)}>
      <FileSpreadsheet size={15} aria-hidden="true" />Xuất Excel
    </button>
    {open && <ScoreExportDialog onClose={() => setOpen(false)} />}
  </>;
}

const NOTE_LABEL = { unpublished: "chưa công bố điểm", ungraded: "chưa chấm xong" } as const;

function ScoreExportDialog({ onClose }: { onClose: () => void }) {
  const [options, setOptions] = useState<ScoreExportOptions | null>(null);
  const [loadError, setLoadError] = useState("");
  const [classId, setClassId] = useState("");
  const [selected, setSelected] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let active = true;
    teacherService.getScoreExportOptions()
      .then(value => {
        if (!active) return;
        setOptions(value);
        setClassId(value.classes[0]?.id ?? "");
      })
      .catch(error => { if (active) setLoadError(error instanceof Error ? error.message : "Không tải được danh sách lớp."); });
    return () => { active = false; };
  }, []);

  const currentClass = useMemo(() => options?.classes.find(item => item.id === classId), [options, classId]);
  const activities = currentClass?.activities ?? [];
  useEffect(() => { setSelected([]); }, [classId]);

  const allSelected = activities.length > 0 && selected.length === activities.length;
  const toggle = (id: string) => setSelected(previous => previous.includes(id) ? previous.filter(item => item !== id) : [...previous, id]);

  async function exportFile() {
    if (!currentClass || !selected.length || busy) return;
    setBusy(true);
    try {
      const data = await teacherService.getScoreExport(currentClass.id, activities.filter(item => selected.includes(item.id)).map(item => item.id));
      const { sheet, fileName } = scoreSheet(data);
      downloadXlsx(sheet, fileName);
      notify.success(`Đã xuất bảng điểm lớp ${data.class.id}.`);
      onClose();
    } catch (error) {
      notify.fail("Không xuất được bảng điểm.", error);
    } finally {
      setBusy(false);
    }
  }

  return <Dialog title="Xuất bảng điểm ra Excel" className="score-export-dialog" onClose={() => { if (!busy) onClose(); }}>
    {loadError ? <p role="alert" className="teacher-state-error">{loadError}</p>
      : !options ? <p className="muted">Đang tải danh sách lớp…</p>
      : !options.classes.length ? <p className="muted">Bạn chưa phụ trách lớp nào.</p>
      : <div className="score-export-form">
        <label className="score-export-field">
          <span>Lớp</span>
          <Select value={classId} onChange={event => setClassId(event.target.value)} disabled={busy}>
            {options.classes.map(item => <option key={item.id} value={item.id}>{`${item.id} · ${item.course}${item.term ? ` · ${item.term}` : ""}`}</option>)}
          </Select>
        </label>
        <fieldset className="score-export-activities" disabled={busy}>
          <legend>
            <span>Bài tập và ca thi của lớp</span>
            {activities.length > 0 && <label className="score-export-all">
              <input type="checkbox" checked={allSelected} onChange={() => setSelected(allSelected ? [] : activities.map(item => item.id))} />
              Chọn tất cả
            </label>}
          </legend>
          {!activities.length ? <p className="muted">Lớp này chưa được giao bài tập hay ca thi nào.</p>
            : <div className="score-export-list">
              {activities.map(item => <label key={item.id} className="score-export-item">
                <input type="checkbox" checked={selected.includes(item.id)} onChange={() => toggle(item.id)} />
                <span className="score-export-title">{item.title}</span>
                <span className={`score-export-tag${item.isExam ? " is-exam" : ""}`}>{item.isExam ? "Ca thi" : "Bài tập"}</span>
                {!item.published && <small className="muted">Chưa công bố điểm, cột sẽ để trống</small>}
              </label>)}
            </div>}
        </fieldset>
        <p className="muted tiny">Điểm thang 10: mỗi bài toán lấy lần nộp điểm cao nhất (ưu tiên điểm giảng viên chấm), bài toán chưa nộp tính 0. Sinh viên chưa nộp bài nào thì ô để trống.</p>
      </div>}
    <div className="score-export-actions">
      <button type="button" className="button" disabled={busy} onClick={onClose}>Hủy</button>
      <button type="button" className="button primary" disabled={busy || !selected.length} onClick={() => void exportFile()}>
        {busy ? "Đang xuất…" : selected.length ? `Xuất ${selected.length} bài` : "Xuất file"}
      </button>
    </div>
  </Dialog>;
}

/** Dựng sheet: STT, MSSV, Họ tên, Email, mỗi bài một cột, Điểm trung bình (bài chưa nộp tính 0, cột không có điểm bỏ qua). */
export function scoreSheet(data: ScoreExport, now = new Date()) {
  const usable = data.activities.filter(item => !item.note);
  const header = ["STT", "MSSV", "Họ và tên", "Email",
    ...data.activities.map(item => item.note ? `${item.title} (${NOTE_LABEL[item.note]})` : item.title),
    "Điểm trung bình"];
  const rows: XlsxCell[][] = data.students.map((student, index) => {
    const scores = data.activities.map(item => item.note ? null : student.scores[item.id] ?? null);
    const average = usable.length
      ? Math.round(usable.reduce((sum, item) => sum + (student.scores[item.id] ?? 0), 0) / usable.length * 100) / 100
      : null;
    return [index + 1, student.studentCode, student.name, student.email, ...scores, average];
  });
  const stamp = `${now.getFullYear()}${String(now.getMonth() + 1).padStart(2, "0")}${String(now.getDate()).padStart(2, "0")}`;
  return {
    fileName: `bang-diem-${data.class.id}-${stamp}.xlsx`.replace(/[\\/:*?"<>|\s]+/g, "-"),
    sheet: {
      name: data.class.id,
      preamble: [
        `Bảng điểm lớp ${data.class.id} · ${data.class.course}`,
        `${data.class.term ? `Học kỳ ${data.class.term} · ` : ""}Xuất lúc ${now.toLocaleString("vi-VN")}`,
        "Điểm thang 10. Ô trống: sinh viên chưa nộp bài. Điểm trung bình tính bài chưa nộp là 0 và bỏ qua cột không có điểm.",
      ],
      header,
      rows,
      widths: [6, 14, 28, 30, ...data.activities.map(item => Math.min(40, Math.max(14, item.title.length + 4))), 16],
    },
  };
}
