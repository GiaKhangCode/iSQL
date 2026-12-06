import type { Problem, WorkspacePart } from "@/data/models";
import { readQuestionDrafts } from "@/shared/lib/sql/sqlQuestionDrafts";

/**
 * Dữ liệu cho màn "Xem lại bài làm trước khi nộp": mỗi câu của mỗi dạng bài kèm đúng script sẽ được gửi đi chấm,
 * và các dấu hiệu script có lệnh thừa (chỉ đoán theo chữ, không chặn việc nộp).
 */
export type ReviewScripts = { ddl?: string; dml?: string; trigger?: string; query?: string };
export type ReviewQuestion = { id: string; index: number; description?: string; script: string; warnings: string[] };
export type ReviewSection = { part: WorkspacePart; questions: ReviewQuestion[] };

const CHECKS: Record<WorkspacePart, (problem: Problem) => { id: string; description?: string }[]> = {
  DDL: problem => problem.ddlChecks || [],
  DML: problem => problem.dmlChecks || [],
  SQL: problem => problem.sqlChecks || [],
  TRIGGER: problem => problem.triggerChecks || [],
};
const SCRIPT_KEY: Record<WorkspacePart, keyof ReviewScripts> = { DDL: "ddl", DML: "dml", SQL: "query", TRIGGER: "trigger" };

export function buildSubmissionReview(problem: Problem, parts: WorkspacePart[], scripts: ReviewScripts): ReviewSection[] {
  return parts.map(part => {
    const raw = scripts[SCRIPT_KEY[part]] || "";
    const checks = CHECKS[part](problem);
    const ids = checks.map(check => check.id);
    // Bài không chia câu: cả ô soạn là một câu.
    const drafts = ids.length ? readQuestionDrafts(raw, ids) : { "": raw };
    const list = ids.length ? checks : [{ id: "", description: undefined }];
    return {
      part,
      questions: list.map((check, index) => {
        const script = (drafts[check.id] || "").trim();
        return { id: check.id, index, description: check.description, script, warnings: script ? scriptWarnings(part, script) : [] };
      }),
    };
  });
}

/** Bỏ chú thích và chuỗi để chữ trong đó không bị hiểu nhầm thành lệnh. */
function stripCode(script: string): string {
  return script
    .replace(/\/\*[\s\S]*?\*\//g, " ")
    .replace(/--[^\r\n]*/g, " ")
    .replace(/N?'(?:[^']|'')*'/g, "''")
    .replace(/\[[^\]\r\n]*\]/g, "x");
}

const STATEMENT = /^(CREATE|ALTER|DROP|INSERT|UPDATE|DELETE|SELECT|WITH|TRUNCATE|EXEC|EXECUTE|MERGE|DECLARE|SET|PRINT|USE)\b/i;

type Statement = { keyword: string; text: string };

/**
 * Tách script thành các lệnh ở cấp ngoài cùng: theo dấu ";", dòng GO, và dòng mở đầu bằng từ khóa lệnh khi không nằm
 * trong ngoặc. "INSERT ... SELECT" (chưa có VALUES) được coi là một lệnh.
 */
function statements(script: string): Statement[] {
  const result: Statement[] = [];
  let current: Statement | null = null;
  let depth = 0;
  const flush = () => { if (current && current.text.trim()) result.push(current); current = null; };
  // CREATE/ALTER TRIGGER phải đứng một mình trong lô lệnh: mọi thứ tới dòng GO là thân trigger.
  const inTrigger = () => current !== null && /^(CREATE|ALTER)$/.test(current.keyword) && /\bTRIGGER\b/i.test(current.text);
  for (const line of stripCode(script).split(/\r?\n/)) {
    if (/^\s*GO\s*$/i.test(line)) { flush(); depth = 0; continue; }
    for (const piece of line.split(/(;)/)) {
      if (piece === ";") { if (depth === 0 && !inTrigger()) flush(); continue; }
      const trimmed = piece.trim();
      if (!trimmed) continue;
      const match = depth === 0 ? STATEMENT.exec(trimmed) : null;
      const keyword = match?.[1].toUpperCase();
      const insertSelect = keyword === "SELECT" && current?.keyword === "INSERT" && !/\bVALUES\b/i.test(current.text);
      const cteBody = keyword === "SELECT" && current?.keyword === "WITH";
      const setOperation = keyword === "SELECT" && current !== null && /\b(UNION(\s+ALL)?|EXCEPT|INTERSECT)\s*$/i.test(current.text);
      if (keyword && !insertSelect && !cteBody && !setOperation && !inTrigger()) {
        flush();
        current = { keyword, text: "" };
      }
      if (!current) current = { keyword: (trimmed.split(/\s+/)[0] || "").toUpperCase(), text: "" };
      current.text += ` ${trimmed}`;
      depth = Math.max(0, depth + (trimmed.match(/\(/g)?.length || 0) - (trimmed.match(/\)/g)?.length || 0));
    }
  }
  flush();
  return result;
}

const DATA_WORDS = new Set(["INSERT", "UPDATE", "DELETE", "MERGE", "TRUNCATE"]);
const STRUCTURE_WORDS = new Set(["CREATE", "ALTER", "DROP"]);

/** Khóa (tiếng Anh, đã có bản dịch) của các cảnh báo cho một câu. */
export function scriptWarnings(part: WorkspacePart, script: string): string[] {
  const list = statements(script);
  const words = new Set(list.map(statement => statement.keyword));
  const warnings: string[] = [];
  if (part === "DDL") {
    if (words.has("SELECT")) warnings.push("Contains a SELECT query, which is not part of a DDL answer");
    if ([...words].some(word => DATA_WORDS.has(word))) warnings.push("Contains INSERT, UPDATE or DELETE statements, which are not part of a DDL answer");
  } else if (part === "DML") {
    if (words.has("SELECT") || words.has("WITH")) warnings.push("Contains a standalone SELECT, usually left over from testing");
    if ([...words].some(word => STRUCTURE_WORDS.has(word))) warnings.push("Contains CREATE, ALTER or DROP statements, which are not part of a DML answer");
  } else if (part === "SQL") {
    const queries = list.filter(statement => statement.keyword === "SELECT" || statement.keyword === "WITH").length;
    if (queries > 1) warnings.push("Contains more than one query; only one query should remain");
    if ([...words].some(word => DATA_WORDS.has(word) || STRUCTURE_WORDS.has(word))) warnings.push("Contains statements that change data or structure, which are not part of a DQL answer");
  } else if (part === "TRIGGER") {
    const outside = list.filter(statement => !(/^(CREATE|ALTER|DROP)$/.test(statement.keyword) && /\bTRIGGER\b/i.test(statement.text)));
    if (outside.length) warnings.push("Contains statements outside the trigger definition, usually left over from testing");
  }
  return warnings;
}
