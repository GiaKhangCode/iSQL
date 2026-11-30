import { matchesListSearch } from "@/shared/lib/listSearch";
import { apiFetch } from "@/shared/api/apiClient";
import { storage } from "@/shared/api/storage";
import type { Assignment, ExamSession, Deadline, ExpectedOutputSample, WorkspacePart, Submission, SubmissionPage, SubmissionSummary } from "@/data/models";
import type { WorkspaceDatabaseState } from "@/shared/types/workspaceDatabase";
import { localDate, localTime, parseServerDateTime } from "@/shared/lib/datetime/serverDateTime";
import type { QueryResult } from "@/shared/types/queryResult";
export type { QueryResult } from "@/shared/types/queryResult";

export interface StudentAssignments {
  classes: { id: string; code: string; name: string; lecturer: string; createdAt?: string | null }[];
  assignments: Assignment[];
  deadlines: Deadline[];
  problems: { id: string; title: string; topic: string; difficulty: string }[];
}

export type ProblemFilters = {
  includeTrending?: boolean;
  search?: string;
  topic?: string;
  difficulty?: string;
  progress?: string;
  includePrivate?: boolean;
};

export interface DashboardStats {
  solved: number;
  easy: number;
  medium: number;
  hard: number;
  continuing: any[];
  deadlines: any[];
  deadlinesError?: string;
}

function localizeSchedule<T extends { date: string; time: string }>(item: T): T {
  if (!item.date || !item.time) return item;
  const timestamp = `${item.date}T${item.time}:00`;
  return { ...item, date: localDate(timestamp), time: localTime(timestamp) };
}

function mapExamSession(item: any): ExamSession {
  return {
    id: item.id,
    title: item.title,
    createdAt: item.createdAt,
    admissionRequired: item.admissionRequired,
    admissionUnlocked: item.admissionUnlocked,
    attemptStatus: item.attemptStatus,
    serverTime: item.serverTime,
    examinationId: item.examinationId,
    sessionIndex: item.sessionIndex,
    room: item.room || "",
    examViolationLimit: item.examViolationLimit || 2,
    proctors: item.proctors || [],
    status: item.sessionStatus,
    date: item.opens ? localDate(item.opens) : "",
    time: item.opens ? localTime(item.opens) : "",
    endDate: item.closes ? localDate(item.closes) : "",
    endTime: item.closes ? localTime(item.closes) : "",
    opensAt: item.opens,
    closesAt: item.closes,
    scope: item.scope,
    audienceType: item.audienceType,
    shortDescription: item.shortDescription,
    description: item.description,
    rules: item.rules,
    bannerUrl: item.bannerUrl,
    submitters: item.submitters,
    problemIds: item.problemIds,
    problemCount: item.problemCount,
    problemDetails: item.problemDetails,
    totalPoints: item.totalPoints,
    score: item.score,
    rank: item.rank,
    leaderboardEnabled: item.leaderboardEnabled,
    aiAllowed: item.aiAllowed,
    examMode: item.examMode,
    showScoresAfterSubmit: item.showScoresAfterSubmit,
    maxSubmissions: item.maxSubmissions,
    submissionCounts: item.submissionCounts,
    leaderboard: item.leaderboard,
    examType: item.examType || item.exam_type || "classic",
    ddlPoints: item.ddlPoints ?? item.ddl_points ?? 30,
    dmlPoints: item.dmlPoints ?? item.dml_points ?? 20,
    sqlPoints: item.sqlPoints ?? item.sql_points ?? 50,
    dmlSeedScript: item.dmlSeedScript || item.dml_seed_script || "",
  } as ExamSession;
}

export const studentApi = {
  submitWorkspaceQuestion: (id: string, input: {part: WorkspacePart; solutionId:string;script:string;source:string;context:string}):Promise<QueryResult> =>
    apiFetch(`/api/problems/${encodeURIComponent(id)}/workspace/questions/submit`,{method:"POST",body:JSON.stringify(input)}),
  getQuestionDatabase: (id: string, input: {part: "DDL" | "DML" | "SQL" | "TRIGGER"; solutionId: string; source: "Practice" | "Assignments" | "ExamSession"; context: string}): Promise<WorkspaceDatabaseState> =>
    apiFetch(`/api/problems/${encodeURIComponent(id)}/workspace/database`, {method:"POST",body:JSON.stringify(input)}),
  /** Bảng "Kết quả mong đợi" của câu DQL, backend tính khi cần (chỉ các bộ dữ liệu không ẩn). */
  getExpectedOutput: (id: string, input: {solutionId: string; source: "Practice" | "Assignments" | "ExamSession"; context: string}): Promise<{visible: boolean; samples: ExpectedOutputSample[]}> =>
    apiFetch(`/api/problems/${encodeURIComponent(id)}/workspace/expected-output`, {method:"POST",body:JSON.stringify(input)}),
  /** Cấu trúc và dữ liệu đang có trong schema riêng của sinh viên (đọc lại từ SQL Server, không chạy script). */
  getCurrentDatabase: (id: string, input: {source: "Practice" | "Assignments" | "ExamSession"; context: string}): Promise<WorkspaceDatabaseState> =>
    apiFetch(`/api/problems/${encodeURIComponent(id)}/workspace/current`, {method:"POST",body:JSON.stringify(input)}),
  /** Làm lại từ đầu: xóa mọi bảng trong schema riêng của sinh viên cho bài này. */
  resetStudentDatabase: (id: string, input: {source: "Practice" | "Assignments" | "ExamSession"; context: string}): Promise<WorkspaceDatabaseState> =>
    apiFetch(`/api/problems/${encodeURIComponent(id)}/workspace/reset`, {method:"POST",body:JSON.stringify(input)}),
  getDashboard: async (): Promise<DashboardStats> => {
    const [dashboardResult, enrolledResult] = await Promise.allSettled([
      apiFetch("/api/student/dashboard") as Promise<DashboardStats>,
      apiFetch("/api/student/assignments") as Promise<StudentAssignments>,
    ]);
    if (dashboardResult.status === "rejected") throw dashboardResult.reason;
    const dashboard = dashboardResult.value;
    if (enrolledResult.status === "rejected") return { ...dashboard, deadlines: [], deadlinesError: "Could not load upcoming deadlines." };
    const enrolled = enrolledResult.value;
    const now = Date.now();
    const deadlines = (enrolled.deadlines || [])
      .filter((item) => item.date && item.time && parseServerDateTime(`${item.date}T${item.time}:00`).getTime() >= now)
      .map(localizeSchedule)
      .sort((a, b) => `${a.date}T${a.time}`.localeCompare(`${b.date}T${b.time}`));
    return { ...dashboard, deadlines };
  },

  getProblems: async (f: ProblemFilters = {}) => {
    const url = "/api/problems";
    // We can add query params if the backend supports it, for now fetch all and filter in frontend or backend
    // Since our backend doesn't take query params yet for get_problems, we filter them here
    const problems: any[] = (await apiFetch(url)).map((problem: any) => ({
      ...problem,
      progress: problem.progress || "Not started",
    }));
    
    return problems.filter(
      (p) =>
        (!f.search || matchesListSearch(f.search,p.title,p.number,p.topics)) &&
        (!f.topic || (p.topics && (p.topics as string[]).includes(f.topic))) &&
        (!f.difficulty || p.difficulty === f.difficulty) &&
        (!f.progress || p.progress === f.progress)
    );
  },

  getProblem: async (id: string, context?: string) => {
    const qs = context ? `?context=${encodeURIComponent(context)}` : "";
    return await apiFetch(`/api/problems/${id}${qs}`);
  },

  getAssignments: async (): Promise<StudentAssignments> => {
    const enrolled = (await apiFetch("/api/student/assignments")) as StudentAssignments;
    return {
      ...enrolled,
      assignments: enrolled.assignments.filter((item: any) => !item.isExamSession).map(localizeSchedule),
      deadlines: (enrolled.deadlines || []).map(localizeSchedule),
    };
  },

  getExaminations: async (): Promise<ExamSession[]> => {
    const enrolled = (await apiFetch("/api/student/assignments")) as StudentAssignments;
    return enrolled.assignments.filter((item: any) => Boolean(item.examinationId)).map(mapExamSession);
  },

  getExamSessionOrExam: async (id: string): Promise<ExamSession | undefined> => {
    const enrolled = (await apiFetch("/api/student/assignments")) as StudentAssignments;
    const found = enrolled.assignments.find((item: any) => item.id === id);
    return found ? mapExamSession(found) : undefined;
  },


  submitWorkspace: async (id: string, input: { part: "DDL" | "DML" | "SQL" | "TRIGGER"; ddl: string; dml: string; query: string; trigger?: string; source: string; context: string }): Promise<QueryResult> => {
    return apiFetch(`/api/problems/${encodeURIComponent(id)}/workspace/submit`, { method: "POST", body: JSON.stringify(input) });
  },

  runWorkspace: async (id: string, input: { solutionId?: string; part: "DDL" | "DML" | "SQL" | "TRIGGER"; ddl: string; dml: string; query: string; trigger?: string; source: string; context: string }): Promise<QueryResult> => {
    return await apiFetch(`/api/problems/${encodeURIComponent(id)}/workspace/run`, { method: "POST", body: JSON.stringify(input) });
  },

  runQuery: async (id: string, query: string, database: string, source = "Practice", context = "Practice", solutionId?: string): Promise<QueryResult> => {
    return await apiFetch(`/api/problems/${id}/run`, {
      method: "POST",
      body: JSON.stringify({ query, database, source, context, solutionId }),
    });
  },

  submitSolution: async (
    id: string,
    query: string,
    database: string,
    source: string = "Practice",
    context: string = "Practice"
  ): Promise<QueryResult> => {
    return await apiFetch(`/api/problems/${id}/submit`, {
      method: "POST",
      body: JSON.stringify({ query, database, source, context }),
    });
  },

  setupExamSessionDb: async (examSessionId: string): Promise<{
    status: string;
    schemaName: string;
    databaseName: string;
    tables: string[];
    examType: string;
    ddlPoints: number;
    dmlPoints: number;
    sqlPoints: number;
    hasSeedScript: boolean;
  }> => {
    return await apiFetch(`/api/exam-sessions/${examSessionId}/setup-db`, { method: "POST" });
  },

  runExamSessionDdl: async (examSessionId: string, script: string): Promise<{
    status: string;
    messages: string[];
    tables: string[];
    schemaName: string;
  }> => {
    return await apiFetch(`/api/exam-sessions/${examSessionId}/run-ddl`, {
      method: "POST",
      body: JSON.stringify({ script }),
    });
  },

  seedExamSessionDml: async (examSessionId: string): Promise<{
    status: string;
    message: string;
    tables: string[];
  }> => {
    return await apiFetch(`/api/exam-sessions/${examSessionId}/seed-dml`, { method: "POST" });
  },

  inspectExamSessionSchema: async (examSessionId: string): Promise<{
    schemaName: string;
    tables: Array<{
      tableName: string;
      rowCount: number;
      columns: Array<{
        name: string;
        type: string;
        maxLen: number | null;
        nullable: boolean;
        isPk: boolean;
        isFk: boolean;
        fkTarget?: string | null;
      }>;
    }>;
    tableCount: number;
    relationships?: Array<{
      fromTable: string;
      fromCol: string;
      toTable: string;
      toCol: string;
    }>;
  }> => {
    return await apiFetch(`/api/exam-sessions/${examSessionId}/schema-inspector`);
  },

  runExamSessionQuery: async (examSessionId: string, query: string): Promise<{
    status: string;
    columns: string[];
    rows: any[][];
    rowCount: number;
  }> => {
    return await apiFetch(`/api/exam-sessions/${examSessionId}/run-query`, {
      method: "POST",
      body: JSON.stringify({ query }),
    });
  },

  submitExamSessionExam: async (
    examSessionId: string,
    ddlScript: string,
    queryAnswers: Record<string, string>
  ): Promise<{
    status: string;
    submissionId: string;
    scorecard: {
      total_score: number;
      max_score: number;
      passed: boolean;
      ddl: { score: number; max_score: number; feedback: string; details: string[] };
      dml: { score: number; max_score: number; feedback: string; details: string[] };
      queries: {
        score: number;
        max_score: number;
        questions: Array<{
          title: string;
          score: number;
          max_score: number;
          status: string;
          message: string;
          table?: any;
        }>;
      };
      schemaName: string;
    };
  }> => {
    return await apiFetch(`/api/exam-sessions/${examSessionId}/submit-exam`, {
      method: "POST",
      body: JSON.stringify({ ddlScript, queryAnswers }),
    });
  },

  getDraft: (id: string) => {
    let prefix = "";
    try {
      const sessionStr = storage.get("sql-practice:session:v1");
      if (sessionStr) {
        const user = JSON.parse(sessionStr);
        if (user && user.id) prefix = user.id + ":";
      }
    } catch (e) {}
    
    return storage.get(`sql-practice:draft:${prefix}${id}`);
  },

  saveDraft: (id: string, query: string) => {
    let prefix = "";
    try {
      const sessionStr = storage.get("sql-practice:session:v1");
      if (sessionStr) {
        const user = JSON.parse(sessionStr);
        if (user && user.id) prefix = user.id + ":";
      }
    } catch (e) {}
    
    storage.set(`sql-practice:draft:${prefix}${id}`, query);
  },

  getPreferences: async () => {
    return await apiFetch("/api/student/preferences");
  },

  toggleFavorite: async (problemId: string) => {
    return await apiFetch(`/api/student/preferences/favorites/${problemId}`, {
      method: "POST"
    });
  },

  createList: async (name: string, problemIds: string[]) => {
    return await apiFetch("/api/student/preferences/lists", {
      method: "POST",
      body: JSON.stringify({ name, problemIds })
    });
  },

  getTrending: async (range: string) => {
    return await apiFetch(`/api/problems/trending?range=${encodeURIComponent(range)}`);
  },

  getSubmissions: async (filters: {
    page?: number; perPage?: number; order?: "asc" | "desc"; search?: string; result?: string; source?: string;
    context?: string; dateFrom?: string; dateTo?: string; focus?: string;
  } = {}): Promise<SubmissionPage> => {
    const params = new URLSearchParams();
    const entries = {
      page: filters.page, per_page: filters.perPage, order: filters.order, search: filters.search, result: filters.result,
      source: filters.source, context: filters.context, date_from: filters.dateFrom, date_to: filters.dateTo, focus: filters.focus,
    };
    Object.entries(entries).forEach(([key, value]) => { if (value) params.append(key, String(value)); });

    const qs = params.toString();
    return await apiFetch(qs ? `/api/submissions?${qs}` : "/api/submissions");
  },

  /** Mọi lần nộp (gồm lưu từng câu) của một bài trong một ngữ cảnh, mới nhất trước. */
  getSubmissionHistory: async (filters: { problemId: string; context: string; source: string }): Promise<Submission[]> => {
    const params = new URLSearchParams({ problem_id: filters.problemId, context: filters.context, source: filters.source });
    return await apiFetch(`/api/submissions/history?${params}`);
  },

  getSubmissionSummary: async (): Promise<SubmissionSummary> => {
    return await apiFetch("/api/submissions/summary");
  },

  getNotifications: async () => {
    return await apiFetch("/api/notifications");
  },
  
  getUnreadCount: async () => {
    return await apiFetch("/api/notifications/unread-count");
  },
  
  markAsRead: async (id: string) => {
    return await apiFetch(`/api/notifications/${id}/read`, { method: "PATCH" });
  },
  
  markAllAsRead: async () => {
    return await apiFetch("/api/notifications/read-all", { method: "PATCH" });
  }
};
