import { useCallback, useEffect, useLayoutEffect, useRef, useState, type CSSProperties } from "react";
import { createPortal } from "react-dom";
import { ChevronLeft, ChevronRight, CircleHelp, X } from "lucide-react";
import { useLanguage } from "@/shared/context/LanguageContext";
import { TranslatedText } from "@/shared/ui/TranslatedText";
import { storage } from "@/shared/api/storage";
import "@/features/workspace/components/WorkspaceTour.css";

/**
 * Hướng dẫn sử dụng trang workspace: lần đầu vào trang thì tự mở, sau đó mở lại bằng nút "?" trên thanh trên cùng.
 * Mỗi bước chỉ vào một vùng của trang (tìm theo selector); bước nào không có trên màn hình hiện tại thì bị bỏ qua.
 * Bước có `tab` bấm sẵn tab đó của khung đề bài (Mô tả / Cơ sở dữ liệu / Bài nộp) rồi mới chỉ vào khung.
 * Trạng thái "đã xem" lưu trên trình duyệt theo từng tài khoản.
 */
type PaneTab = "Description" | "Database" | "Submission";
// group: khoanh chung mọi phần tử khớp selector (vd. cả hàng nút dạng bài) thay vì chỉ phần tử đầu tiên.
// before: bấm sẵn phần tử này (nếu có) trước khi chỉ, vd. chuyển sang "CSDL của bạn" để nút Làm lại từ đầu hiện ra.
type TourStep = { title: string; body: string; targets?: string[]; tab?: PaneTab; group?: boolean; before?: string };

const paneTab = (tab: PaneTab) => `[role="tab"][id$="-tab-${tab}"]`;

const STEPS: TourStep[] = [
  { title: "Welcome to the workspace", body: "This short guide shows where everything is. Use > and < (or the arrow keys) to move between steps." },
  { title: "Sections", body: "Each button is one section of the problem: DDL builds and changes table structures, DML adds, changes and deletes data, DQL queries data, and Trigger creates triggers. Click a section to switch to it.", targets: [".problem-workspace-tabs .workspace-tab-group"], group: true },
  { title: "Question list", body: "The open section also shows the question you are on. Click it to open the list of every question in that section and pick one. Questions you have worked on are marked Done.", targets: [".problem-workspace-tabs .workspace-stage-tab.active"] },
  { title: "Previous and next question", body: "← and → move to the previous or next question in the same section.", targets: [".workspace-question-steppers"] },
  { title: "Problem panel", body: "The Description tab shows the problem and what the selected question asks for.", targets: [".workspace-reading-pane"], tab: "Description" },
  { title: "Database tab", body: "The Database tab shows the database used by the selected question.", targets: [".workspace-reading-pane"], tab: "Database" },
  { title: "Reference database", body: "DDL only. Shows the problem's database structure for this question, so you can compare it with yours.", targets: [".workspace-database-view-switch button:first-child"], tab: "Database", before: ".workspace-database-view-switch button:first-child" },
  { title: "Database diagram", body: "The tables and how they are linked: columns, data types, primary keys and foreign keys.", targets: [".workspace-database-content .database-schema-panel"], tab: "Database" },
  { title: "Table data", body: "The sample rows of each table, with the number of rows. Questions that start from an empty database have no data here.", targets: [".workspace-database-data"], tab: "Database" },
  { title: "Your database", body: "DDL only. Shows the tables your runs have created. Each run continues on this database, but grading runs your script on a fresh database.", targets: [".workspace-database-view-switch button:last-child"], tab: "Database", before: ".workspace-database-view-switch button:last-child" },
  { title: "Start over", body: "Deletes every table in your database so you can start again. You are asked to confirm before anything is deleted.", targets: [".workspace-database-reset-button", ".workspace-database-view-switch button:last-child"], tab: "Database", before: ".workspace-database-view-switch button:last-child" },
  { title: "Submission tab", body: "Lists every question you saved and every whole-problem submission, with the result and the script that was sent. Click a question to see its details. The number of whole-problem submissions used is shown here too.", targets: [".workspace-reading-pane"], tab: "Submission" },
  { title: "Script editor", body: "Write the script for the selected question here. Each question keeps its own script, and drafts are saved in this browser.", targets: [".stage-code", ".editor-pane"] },
  { title: "Run all", body: "Runs the whole script in the editor. Running is only a test and is not graded.", targets: [".workspace-run-slot .button.primary", ".stage-run-actions .button.primary"] },
  { title: "Run selected", body: "Highlight part of the script, then click this to run only that part. The button works only while some text is highlighted.", targets: [".workspace-run-slot .button:not(.primary)", ".stage-run-actions .button:not(.primary)"] },
  { title: "Output", body: "Messages, errors and result tables from your latest run appear here. Click its header to open or close the panel.", targets: [".workspace-output"] },
  { title: "Save this question", body: "After each run, a Submit this question button appears on the output bar. It saves the current question and grades it right away with a provisional score. It only works while the script is unchanged since your last run. Saving a question does not count as a submission; use Submit to record the whole problem.", targets: [".workspace-question-submit", ".workspace-output-header"] },
  { title: "Submit", body: "Submitting grades your work. Each script is run on its own on a fresh database and compared with the reference answer, so every script must work by itself, even if Your database already looks right.", targets: [".workspace-submit-exit", ".workspace-submit-current"] },
  { title: "Exit", body: "Leave the workspace. You can submit before leaving, or keep your draft and continue later.", targets: [".workspace-exit-button"] },
  { title: "Need this again?", body: "Click ? to open this guide at any time.", targets: [".workspace-tour-trigger"] },
];

const OPEN_EVENT = "workspace-tour:open";
const seenKey = (userId: string) => `workspace-tour:v1:${userId}`;

function visibleElements(selector: string): HTMLElement[] {
  return [...document.querySelectorAll<HTMLElement>(selector)].filter(element => {
    const rect = element.getBoundingClientRect();
    return rect.width > 0 && rect.height > 0;
  });
}

/** Phần tử được chỉ của một bước: phần tử đầu tiên đang hiện, hoặc mọi phần tử khớp khi bước khoanh cả nhóm. */
function stepTargets(step: TourStep): HTMLElement[] {
  for (const selector of step.targets ?? []) {
    const found = visibleElements(selector);
    if (found.length) return step.group ? found : [found[0]];
  }
  return [];
}

function unionRect(elements: HTMLElement[]): DOMRect | null {
  if (!elements.length) return null;
  const rects = elements.map(element => element.getBoundingClientRect());
  const left = Math.min(...rects.map(r => r.left)), top = Math.min(...rects.map(r => r.top));
  return new DOMRect(left, top, Math.max(...rects.map(r => r.right)) - left, Math.max(...rects.map(r => r.bottom)) - top);
}

const nextFrames = () => new Promise<void>(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve())));

/** Bấm tab và nút cần thiết cho một bước; trả về false khi trang không có tab đó. */
function prepareStep(step: TourStep): boolean {
  if (step.tab) {
    const tab = visibleTarget([paneTab(step.tab)]);
    if (!tab) return false;
    if (tab.getAttribute("aria-selected") !== "true") tab.click();
  }
  if (step.before) {
    const button = visibleTarget([step.before]);
    if (button && button.getAttribute("aria-pressed") !== "true") button.click();
  }
  return true;
}

function visibleTarget(selectors?: string[]): HTMLElement | null {
  for (const selector of selectors ?? []) {
    for (const element of document.querySelectorAll<HTMLElement>(selector)) {
      const rect = element.getBoundingClientRect();
      if (rect.width > 0 && rect.height > 0) return element;
    }
  }
  return null;
}

/** Nút "?" trên thanh trên cùng để mở lại hướng dẫn. */
export function WorkspaceTourButton() {
  const { t: tr } = useLanguage("workspace");
  return <button type="button" className="icon-button workspace-tour-trigger" aria-label={tr("Workspace guide")} title={tr("Workspace guide")}
    onClick={() => window.dispatchEvent(new Event(OPEN_EVENT))}><CircleHelp size={17} aria-hidden="true" /></button>;
}

export function WorkspaceTour({ userId, enabled }: { userId: string; enabled: boolean }) {
  const { t: tr } = useLanguage("workspace");
  const [steps, setSteps] = useState<TourStep[] | null>(null);
  const [index, setIndex] = useState(0);
  const [rect, setRect] = useState<DOMRect | null>(null);
  const [cardSize, setCardSize] = useState({ width: 340, height: 180 });
  const card = useRef<HTMLDivElement>(null);
  const nextButton = useRef<HTMLButtonElement>(null);

  const opening = useRef(false);
  const open = useCallback(async () => {
    if (opening.current) return;
    opening.current = true;
    // Chỉ giữ những bước có vùng đang hiện trên màn hình (bước chào không cần vùng). Vùng nằm trong một tab hoặc chỉ hiện
    // sau khi bấm nút thì phải bấm thử rồi đợi React vẽ xong mới biết có hay không.
    const available: TourStep[] = [];
    for (const step of STEPS) {
      if (!step.targets) { available.push(step); continue; }
      if (step.tab || step.before) {
        if (step.tab && !prepareStep(step)) continue;
        if (!step.tab) prepareStep(step);
        await nextFrames();
      }
      if (stepTargets(step).length) available.push(step);
    }
    visibleTarget([paneTab("Description")])?.click();
    opening.current = false;
    setIndex(0);
    setSteps(available);
  }, []);

  const close = useCallback(() => {
    storage.set(seenKey(userId), "1");
    // Trả khung đề bài về tab Mô tả như lúc mới vào trang.
    visibleTarget([paneTab("Description")])?.click();
    setSteps(null);
  }, [userId]);

  useEffect(() => {
    if (!enabled) return;
    const start = () => { void open(); };
    window.addEventListener(OPEN_EVENT, start);
    // Lần đầu: đợi trang dựng xong bố cục rồi mới mở.
    const timer = storage.get(seenKey(userId)) ? undefined : window.setTimeout(start, 700);
    return () => { window.removeEventListener(OPEN_EVENT, start); if (timer) window.clearTimeout(timer); };
  }, [enabled, open, userId]);

  const step = steps?.[index];
  const last = steps ? index === steps.length - 1 : false;

  // Đo lại vùng được chỉ khi đổi bước, đổi cỡ cửa sổ hoặc vùng đó đổi kích thước.
  useLayoutEffect(() => {
    if (!step) return;
    // Bấm tab trước; nút "before" nằm trong tab đó nên được bấm ở khung hình sau.
    prepareStep({ ...step, before: undefined });
    let targets: HTMLElement[] = [];
    const measure = () => setRect(unionRect(targets));
    const observer = new ResizeObserver(measure);
    // Tab vừa bấm cần một khung hình để React vẽ nội dung mới rồi mới đo.
    let frame = requestAnimationFrame(() => {
      if (step.before) prepareStep({ ...step, tab: undefined });
      frame = requestAnimationFrame(() => {
        targets = stepTargets(step);
        measure();
        targets[0]?.scrollIntoView({ block: "nearest", inline: "nearest" });
        targets.forEach(target => observer.observe(target));
      });
    });
    window.addEventListener("resize", measure);
    window.addEventListener("scroll", measure, true);
    return () => { cancelAnimationFrame(frame); observer.disconnect(); window.removeEventListener("resize", measure); window.removeEventListener("scroll", measure, true); };
  }, [step]);

  useLayoutEffect(() => {
    if (!card.current) return;
    const { offsetWidth, offsetHeight } = card.current;
    setCardSize(previous => previous.width === offsetWidth && previous.height === offsetHeight ? previous : { width: offsetWidth, height: offsetHeight });
  });

  useEffect(() => { if (step) nextButton.current?.focus(); }, [step]);

  useEffect(() => {
    if (!steps) return;
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") { event.preventDefault(); close(); }
      else if (event.key === "ArrowRight") { event.preventDefault(); if (last) close(); else setIndex(value => value + 1); }
      else if (event.key === "ArrowLeft") { event.preventDefault(); setIndex(value => Math.max(0, value - 1)); }
      else if (event.key === "Tab" && card.current) {
        // Giữ tiêu điểm trong thẻ hướng dẫn.
        const focusable = [...card.current.querySelectorAll<HTMLElement>("button:not(:disabled)")];
        if (!focusable.length) return;
        const first = focusable[0], end = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); end.focus(); }
        else if (!event.shiftKey && document.activeElement === end) { event.preventDefault(); first.focus(); }
      }
    };
    window.addEventListener("keydown", onKey, true);
    return () => window.removeEventListener("keydown", onKey, true);
  }, [steps, last, close]);

  if (!steps || !step) return null;

  const gap = 12, margin = 12, pad = 6;
  const viewportWidth = window.innerWidth, viewportHeight = window.innerHeight;
  let cardStyle: CSSProperties;
  if (rect) {
    // Đặt thẻ ngoài vùng được chỉ để không che nội dung: dưới, trên, phải, trái; không chỗ nào vừa thì đè lên giữa vùng.
    const clampTop = (value: number) => Math.max(margin, Math.min(viewportHeight - cardSize.height - margin, value));
    const clampLeft = (value: number) => Math.max(margin, Math.min(viewportWidth - cardSize.width - margin, value));
    const below = rect.bottom + pad + gap;
    const above = rect.top - pad - gap - cardSize.height;
    const right = rect.right + pad + gap;
    const left = rect.left - pad - gap - cardSize.width;
    const centeredLeft = clampLeft(rect.left + rect.width / 2 - cardSize.width / 2);
    const alignedTop = clampTop(rect.top);
    cardStyle = below + cardSize.height <= viewportHeight - margin ? { top: below, left: centeredLeft }
      : above >= margin ? { top: above, left: centeredLeft }
      : right + cardSize.width <= viewportWidth - margin ? { top: alignedTop, left: right }
      : left >= margin ? { top: alignedTop, left }
      : { top: clampTop(rect.top + rect.height / 2 - cardSize.height / 2), left: centeredLeft };
  } else {
    cardStyle = { top: Math.max(margin, (viewportHeight - cardSize.height) / 2), left: Math.max(margin, (viewportWidth - cardSize.width) / 2) };
  }

  return createPortal(<div className="workspace-tour" role="presentation">
    {rect
      ? <div className="workspace-tour-spotlight" style={{ top: rect.top - pad, left: rect.left - pad, width: rect.width + pad * 2, height: rect.height + pad * 2 }} />
      : <div className="workspace-tour-backdrop" />}
    <div ref={card} className="workspace-tour-card" style={cardStyle} role="dialog" aria-modal="true" aria-labelledby="workspace-tour-title" aria-describedby="workspace-tour-body">
      <div className="workspace-tour-head">
        <span className="workspace-tour-count"><TranslatedText>{tr("Step {value0} of {value1}", { value0: index + 1, value1: steps.length })}</TranslatedText></span>
        <button type="button" className="workspace-tour-close" aria-label={tr("Skip")} title={tr("Skip")} onClick={close}><X size={15} aria-hidden="true" /></button>
      </div>
      <h2 id="workspace-tour-title"><TranslatedText>{tr(step.title)}</TranslatedText></h2>
      <p id="workspace-tour-body"><TranslatedText>{tr(step.body)}</TranslatedText></p>
      <div className="workspace-tour-actions">
        <button type="button" className="workspace-tour-skip" onClick={close}><TranslatedText>{tr("Skip")}</TranslatedText></button>
        <div className="workspace-tour-nav">
          <button type="button" className="button workspace-tour-step" aria-label={tr("Previous step")} title={tr("Previous step")} disabled={index === 0} onClick={() => setIndex(value => Math.max(0, value - 1))}><ChevronLeft size={16} aria-hidden="true" /></button>
          {last
            ? <button ref={nextButton} type="button" className="button primary" onClick={close}><TranslatedText>{tr("Start working")}</TranslatedText></button>
            : <button ref={nextButton} type="button" className="button primary workspace-tour-step" aria-label={tr("Next step")} title={tr("Next step")} onClick={() => setIndex(value => value + 1)}><ChevronRight size={16} aria-hidden="true" /></button>}
        </div>
      </div>
    </div>
  </div>, document.body);
}
