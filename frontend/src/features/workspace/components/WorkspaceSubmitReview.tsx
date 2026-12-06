import { useMemo, useState } from "react";
import CodeMirror from "@uiw/react-codemirror";
import { AlertTriangle, ChevronRight, PencilLine } from "lucide-react";
import type { Problem, WorkspacePart } from "@/data/models";
import { useLanguage } from "@/shared/context/LanguageContext";
import { TranslatedText } from "@/shared/ui/TranslatedText";
import { WORKSPACE_PART_LABELS } from "@/shared/lib/workspace/workspaceParts";
import { questionSummary } from "@/shared/lib/workspace/questionLabel";
import { sqlEditorExtensions } from "@/shared/components/sqlEditorExtensions";
import { buildSubmissionReview, type ReviewScripts } from "@/shared/lib/workspace/submissionReview";
import "@/features/workspace/components/WorkspaceSubmitReview.css";

/**
 * Nội dung hộp thoại nộp bài: nhắc xóa lệnh thừa, rồi liệt kê mọi câu của mọi dạng bài với đúng script sẽ được chấm.
 * Câu có dấu hiệu lệnh thừa được đánh dấu (chỉ nhắc, không chặn). Nút Sửa đóng hộp thoại và mở câu đó trong editor.
 */
export function WorkspaceSubmitReview({ problem, parts, scripts, onEdit }: {
  problem: Problem;
  parts: WorkspacePart[];
  scripts: ReviewScripts;
  onEdit?: (part: WorkspacePart, questionId: string) => void;
}) {
  const { t: tr } = useLanguage("workspace");
  const questionNumber = (index: number) => tr("Question {value0} {value1}", { value0: index + 1, value1: "" }).trim();
  const sections = useMemo(() => buildSubmissionReview(problem, parts, scripts), [problem, parts, scripts]);
  const [open, setOpen] = useState<string | null>(null);
  const flagged = sections.reduce((count, section) => count + section.questions.filter(question => question.warnings.length).length, 0);
  const empty = sections.reduce((count, section) => count + section.questions.filter(question => !question.script).length, 0);

  return <div className="workspace-submit-review">
    <div className="workspace-submit-review-notice" role="note">
      <AlertTriangle size={16} aria-hidden="true" />
      <p><TranslatedText>{tr("The grader uses the whole script in each question's editor. Delete leftover statements (test SELECTs, DROPs, half-finished code) before submitting, or that question may be marked wrong.")}</TranslatedText></p>
    </div>
    {(flagged > 0 || empty > 0) && <p className="workspace-submit-review-summary">
      {flagged > 0 && <span className="is-warning"><TranslatedText>{tr("{value0} question(s) may contain leftover statements", { value0: flagged })}</TranslatedText></span>}
      {empty > 0 && <span><TranslatedText>{tr("{value0} question(s) not answered", { value0: empty })}</TranslatedText></span>}
    </p>}
    <div className="workspace-submit-review-list">
      {sections.map(section => {
        const answered = section.questions.filter(question => question.script).length;
        return <section key={section.part} className="workspace-submit-review-part">
          <h3>{WORKSPACE_PART_LABELS[section.part]} <small><TranslatedText>{tr("{value0}/{value1} questions answered", { value0: answered, value1: section.questions.length })}</TranslatedText></small></h3>
          {section.questions.map(question => {
            const key = `${section.part}:${question.id}`;
            const expanded = open === key && Boolean(question.script);
            const summary = questionSummary(question.description, 60);
            const lines = question.script ? question.script.split(/\r?\n/).length : 0;
            return <div key={key} className={`workspace-submit-review-question${question.warnings.length ? " has-warning" : ""}${question.script ? "" : " is-empty"}`}>
              <div className="workspace-submit-review-row">
                <button type="button" className="workspace-submit-review-toggle" aria-expanded={question.script ? expanded : undefined} disabled={!question.script}
                  onClick={() => setOpen(expanded ? null : key)}>
                  <ChevronRight size={14} aria-hidden="true" className={expanded ? "is-open" : ""} />
                  <b><TranslatedText>{questionNumber(question.index)}</TranslatedText></b>
                  {summary && <span className="workspace-submit-review-desc" title={question.description}>{summary}</span>}
                </button>
                <span className="workspace-submit-review-meta">
                  {question.script
                    ? <TranslatedText>{tr("{value0} lines", { value0: lines })}</TranslatedText>
                    : <TranslatedText>{tr("Not answered")}</TranslatedText>}
                </span>
                {onEdit && <button type="button" className="button workspace-submit-review-edit" onClick={() => onEdit(section.part, question.id)}>
                  <PencilLine size={13} aria-hidden="true" /><TranslatedText>{tr("Edit")}</TranslatedText>
                </button>}
              </div>
              {question.warnings.map(warning => <p key={warning} className="workspace-submit-review-warning"><AlertTriangle size={13} aria-hidden="true" /><TranslatedText>{tr(warning)}</TranslatedText></p>)}
              {expanded && <div className="workspace-submit-review-code">
                <CodeMirror value={question.script} readOnly editable={false} extensions={sqlEditorExtensions} maxHeight="240px"
                  basicSetup={{ lineNumbers: true, foldGutter: false, highlightActiveLine: false, highlightActiveLineGutter: false }}
                  aria-label={`${questionNumber(question.index)} ${WORKSPACE_PART_LABELS[section.part]}`} />
              </div>}
            </div>;
          })}
        </section>;
      })}
    </div>
  </div>;
}
