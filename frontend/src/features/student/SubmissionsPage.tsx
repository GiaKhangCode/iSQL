import { useListOrder } from "@/shared/components/ListSortSelect";
import { useListDateFilters } from "@/shared/components/ListDateFilters";
import { Table, TableRow } from "@/shared/ui/Table";
import { TranslatedText } from "@/shared/ui/TranslatedText";
import { useLanguage } from "@/shared/context/LanguageContext";
import { useEffect, useRef, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { studentApi } from "@/features/student/studentApi";
import { type Submission } from "@/data/models";
import { SubmissionDetails } from "@/shared/components/SubmissionDetails";
import { useLoad } from "@/shared/hooks/useLoad";
import { useDebounced } from "@/shared/hooks/useDebounced";
import { Empty, ErrorState, Loading, Status } from "@/shared/ui/ui";
import { submissionTimeLabel } from "@/shared/lib/datetime/serverDateTime";
import { Layers, ListFilter } from "lucide-react";
import { TeacherListFilters } from "@/shared/components/TeacherListFilters";

const SUBMISSION_PAGE_SIZE = 15;

/** Số và tên bài toán lấy ngay từ dòng bài nộp; bài đã bị xóa thì không có số. */
function problemOf(submission: Submission) {
  const known = submission.problemNumber != null;
  return {
    id: submission.problemId,
    number: known ? submission.problemNumber : "?",
    title: known ? submission.problem : "Unknown problem",
  };
}

export function SubmissionsPage() {
  const order=useListOrder();
  const dates = useListDateFilters();
  const { t: tr, locale: uiLocale } = useLanguage("student");
  const [selected, setSelected] = useState<Submission | null>(null);
  const [search, setSearch] = useState("");
  const [result, setResult] = useState("");
  const [source, setSource] = useState("");
  const [params, setParams] = useSearchParams();
  const context = params.get("context") || "";
  const requestedSubmission = useRef(params.get("submission"));
  const desktopListRef = useRef<HTMLDivElement>(null);
  const mobileListRef = useRef<HTMLDivElement>(null);
  const query = useDebounced(search.trim());
  // Trang gắn với bộ lọc: đổi bộ lọc thì tự về trang 1 mà không tải thừa trang cũ.
  const filterKey = JSON.stringify([query, result, source, context, dates.key, order.value]);
  const [pageState, setPageState] = useState({ key: filterKey, page: 1 });
  const page = pageState.key === filterKey ? pageState.page : 1;
  const setPage = (next: number) => setPageState({ key: filterKey, page: next });
  const { data: response, loading, error, mutate } = useLoad(
    () => studentApi.getSubmissions({
      page, perPage: SUBMISSION_PAGE_SIZE, search: query, result, source, context,
      dateFrom: dates.created.from, dateTo: dates.created.to,
      order: order.value === "ascending" ? "asc" : "desc",
      focus: requestedSubmission.current || undefined,
    }),
    [filterKey, page],
  );
  useEffect(() => {
    const refresh = () => { void mutate(); };
    window.addEventListener("focus", refresh);
    return () => window.removeEventListener("focus", refresh);
  }, [mutate]);
  const data = response?.data;
  const total = response?.total ?? 0;
  const currentPage = response?.page ?? page;
  const pageCount = Math.max(1, Math.ceil(total / SUBMISSION_PAGE_SIZE));
  const firstIndex = (currentPage - 1) * SUBMISSION_PAGE_SIZE;
  useEffect(() => {
    desktopListRef.current?.scrollTo({ top: 0 });
    mobileListRef.current?.scrollTo({ top: 0 });
  }, [currentPage, filterKey]);
  useEffect(() => {
    if (!response) return;
    const requested = requestedSubmission.current;
    if (requested) {
      requestedSubmission.current = null;
      setPage(response.page);
      const match = response.data.find(item => item.id === requested);
      if (match) {setSelected(match);return;}
    }
    setSelected((previous) => response.data.find(submission => submission.id === previous?.id) || response.data[0] || null);
  }, [response]);
  function selectSubmission(submission: Submission) {
    setSelected(submission);
    setParams(context ? {context, submission:submission.id} : {submission:submission.id},{replace:true});
  }
  return (
    <section className="page submissions-page compact-tables-page compact-student-submissions">
      <h1 className="sr-only"><TranslatedText>{tr("Submissions")}</TranslatedText></h1>
      <div className="submissions-split">
      <div className="submissions-list-column">
      <div className="submissions-results-frame">
      <p className="submission-history-caption"><TranslatedText>{tr("Each attempt contains all answers sent using Submit at the top of the workspace.")}</TranslatedText></p>
      <TeacherListFilters order={order} suggestions={(data||[]).map(item=>({id:item.id,title:item.contextTitle || item.context || item.problemId,description:item.result}))} dates={dates} collapsible={false} search={search} onSearchChange={setSearch} searchLabel="Tìm kỳ thi…"
        filters={[
          { key: "source", label: tr("Source"), value: source, defaultValue: "", onChange: setSource,
            icon: <Layers size={17} aria-hidden="true" />, options: [{ value: "", label: tr("All sources") },
              ...["Practice", "Assignments", "ExamSession"].map(value => ({ value, label: tr(value) }))] },
          { key: "result", label: tr("Result"), value: result, defaultValue: "", onChange: setResult,
            icon: <ListFilter size={17} aria-hidden="true" />, options: [{ value: "", label: tr("All results") },
              ...["Accepted", "Partial", "Wrong Answer", "Runtime Error", "Time Limit Exceeded", "Rejected"].map(value => ({ value, label: tr(value) }))] },
        ]} />
      {loading && !data ? (
        <Loading variant="table" columns={4} />
      ) : error ? (
        <ErrorState title={tr("Could not load submissions")} message={tr(error)} onRetry={() => window.location.reload()} />
      ) : !data?.length ? (
        <Empty title={tr("No submissions found")}>
          <TranslatedText>{tr("Your attempts will appear here. Try changing the filters or")}</TranslatedText>{" "}
          <Link to="/assignments"><TranslatedText>{tr("view assignments")}</TranslatedText></Link>.
        </Empty>
      ) : (
        <>
          <div
            className="table-scroll submissions-desktop"
            ref={desktopListRef}
            aria-busy={loading}
            tabIndex={0}
            aria-label={tr("Submission history")}
          >
            <Table className="submissions-table">
              <colgroup><col style={{ width: "40%" }} /><col style={{ width: "23%" }} /><col style={{ width: "15%" }} /><col style={{ width: "22%" }} /></colgroup>
              <thead>
                <tr>
                  <th><TranslatedText>{tr("Examination")}</TranslatedText></th>
                  <th><TranslatedText>{tr("Source")}</TranslatedText></th>
                  <th><TranslatedText>{tr("Result")}</TranslatedText></th>
                  <th><TranslatedText>{tr("Submitted ↓")}</TranslatedText></th>
                </tr>
              </thead>
              <tbody>
                {data.map((s: Submission) => {
                  const p = problemOf(s);
                  return (
                    <TableRow selected={selected?.id === s.id} key={s.id} className={selected?.id === s.id ? "selected" : undefined} onClick={() => selectSubmission(s)}>
                      <td>
                        <button type="button" className="submission-select-button" onClick={() => selectSubmission(s)} aria-pressed={selected?.id === s.id}>
                          {s.contextTitle || s.context || p.title}
                        </button>
                      </td>
                      <td>
                        <TranslatedText>{tr(s.source)}</TranslatedText>
                        <small>{s.contextTitle || s.context}</small>
                      </td>
                      <td>
                        <Status value={s.scoreVisible === false ? "Awaiting grading" : s.appealStatus || s.result} />
                      </td>
                      <td className="muted">
                        <TranslatedText>{tr(submissionTimeLabel(s.submittedAt, uiLocale))}</TranslatedText>
                      </td>
                    </TableRow>
                  );
                })}
              </tbody>
            </Table>
          </div>
          <div
            className="submission-mobile-list"
            ref={mobileListRef}
            aria-busy={loading}
            aria-label={tr("Submission history")}
          >
            {data.map((s: Submission) => {
              const p = problemOf(s);
              return (
                <button
                  className={`submission-mobile-row${selected?.id === s.id ? " selected" : ""}`}
                  aria-pressed={selected?.id === s.id}
                  key={s.id}
                  onClick={() => selectSubmission(s)}
                >
                  <span className="submission-mobile-main">
                    <span className="submission-mobile-problem">
                      <b>
                        {s.contextTitle || s.context || p.title}
                      </b>
                      <small><TranslatedText>{tr(s.source)}</TranslatedText> · {s.contextTitle || s.context}</small>
                    </span>
                    <Status value={s.scoreVisible === false ? "Awaiting grading" : s.appealStatus || s.result} />
                  </span>
                  <span className="submission-mobile-meta">
                    <small><TranslatedText>{tr(submissionTimeLabel(s.submittedAt, uiLocale))}</TranslatedText></small>
                  </span>
                </button>
              );
            })}
          </div>
          <div className="submissions-pagination-footer">
            <p aria-live="polite"><TranslatedText>{tr("Showing")}</TranslatedText> {firstIndex + 1}–{Math.min(firstIndex + SUBMISSION_PAGE_SIZE, total)} <TranslatedText>{tr("of")}</TranslatedText> {total} <TranslatedText>{tr(order.value === "ascending" ? "submissions · Oldest first" : "submissions · Newest first")}</TranslatedText></p>
            <nav className="submissions-pagination" aria-label={tr("Submission pages")}>
              <button type="button" className="button" disabled={currentPage === 1} onClick={() => setPage(currentPage - 1)}><TranslatedText>{tr("← Previous")}</TranslatedText></button>
              <span><TranslatedText>{tr("Page")}</TranslatedText> {currentPage} <TranslatedText>{tr("of")}</TranslatedText> {pageCount}</span>
              <button type="button" className="button" disabled={currentPage === pageCount} onClick={() => setPage(currentPage + 1)}><TranslatedText>{tr("Next →")}</TranslatedText></button>
            </nav>
          </div>
        </>
      )}
      </div>
      </div>
      <aside className="submission-inline-panel" aria-label={tr("Selected submission details")}>
      {selected ? (
        <SubmissionDetails
          key={selected.id}
          inline
          submission={selected}
          problem={problemOf(selected)}
          onClose={() => setSelected(null)}
        />
      ) : (
        <Empty title={tr("Submission details")}><TranslatedText>{tr("Select a submission to view its result and submitted SQL.")}</TranslatedText></Empty>
      )}
      </aside>
      </div>
    </section>
  );
}
