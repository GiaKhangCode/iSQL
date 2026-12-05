import { apiFetch } from "@/shared/api/apiClient";

export interface AdminUser {
  id?: string;
  name: string;
  email: string;
  /** Loại danh tính: người học hay nhân sự. Quyền nằm ở `roles` (vai trò động), không ở đây. */
  account_type: "student" | "staff";
  roles?: { id: string; name: string }[];
  status: "Active" | "Inactive" | string;
  lastActive: string;
  joined: string;
  detail: string;
}

/** A role that can be chosen when creating an account (`GET /api/admin/users/role-options`). */
export interface RoleOption {
  id: string;
  name: string;
}

export const ACCOUNT_TYPE_LABELS: Record<AdminUser["account_type"], string> = {
  student: "Student",
  staff: "Staff",
};

/** Tên các vai trò của một tài khoản, hoặc nhãn loại tài khoản khi chưa có vai trò nào. */
export function userRoleNames(user: Pick<AdminUser, "account_type" | "roles">): string {
  const names = (user.roles || []).map((role) => role.name);
  return names.length ? names.join(", ") : ACCOUNT_TYPE_LABELS[user.account_type] || "—";
}

/** A person who may be assigned to teach a class (active account holding `class.teach`). */
export interface InstructorOption {
  id: string;
  name: string;
  email?: string;
  department?: string | null;
}

/**
 * Lecturer picker options for one class: everyone who may teach, plus the class's current lecturer
 * even if they no longer may (the backend keeps existing assignments, so the select must still show them).
 */
export function lecturerOptionsFor(
  eligible: InstructorOption[],
  current?: { lecturerId?: string; lecturer?: string } | null,
): InstructorOption[] {
  const id = current?.lecturerId;
  if (!id || id === "Unassigned" || eligible.some((option) => option.id === id)) return eligible;
  return [{ id, name: current?.lecturer || id }, ...eligible];
}

export type ServiceHealth = { key: "mysql" | "sqlserver" | "redis"; ok: boolean; ms: number; detail: string | null };
export type NamedCount = { count: number; names: string[] };
export type OverviewAttention = { usersWithoutRole: NamedCount; accessManagers: NamedCount; unassignedClasses: number | null };
export type UpcomingExam = { id: string; title: string; opens: string | null; closes: string | null; status: "Live" | "Upcoming"; students: number };
export type SandboxSummary = {
  totals: { student: number; orphan: number; temporary: number };
  classes: { id: string; course: string; term: string; schemas: number; openActivities: string[] }[];
  openActivities: string[];
};

export type UserFilters = {
  page?: number; perPage?: number; order?: "asc" | "desc"; search?: string; role?: string; status?: string;
  accountType?: string; dateFrom?: string; dateTo?: string;
  /** Email: return the page that contains this account. */
  focus?: string;
};
/** Một lượt import tài khoản từ CSV: queued → running (băm mật khẩu) → saving → done | failed. */
export type UserImportStatus = {
  id: string;
  status: "queued" | "running" | "saving" | "done" | "failed";
  total_processed: number;
  hashed_count: number;
  success_count: number;
  failed_count: number;
  errors: { row: number; email: string; error: string }[];
  message: string | null;
};
export type UserPage ={ data: AdminUser[]; total: number; page: number; perPage: number };

export const adminService = {
  /** One page of accounts; filtering, searching and sorting (by creation date) happen on the server. */
  async getUsers(filters: UserFilters = {}): Promise<UserPage> {
    const params = new URLSearchParams();
    const entries = {
      page: filters.page, per_page: filters.perPage, order: filters.order, search: filters.search, role: filters.role,
      status: filters.status, account_type: filters.accountType, date_from: filters.dateFrom, date_to: filters.dateTo, focus: filters.focus,
    };
    Object.entries(entries).forEach(([key, value]) => { if (value) params.append(key, String(value)); });
    const qs = params.toString();
    return apiFetch(qs ? `/api/admin/users?${qs}` : "/api/admin/users");
  },

  /** One account by id or email; rejects with status 404 when it does not exist. */
  async getUser(idOrEmail: string): Promise<AdminUser> {
    return apiFetch(`/api/admin/users/${encodeURIComponent(idOrEmail)}`);
  },

  /** Every account as CSV text. */
  async exportUsers(): Promise<string> {
    return apiFetch("/api/admin/users/export");
  },

  /** Roles selectable when creating an account, sorted by name. */
  async getRoleOptions(): Promise<RoleOption[]> {
    return apiFetch("/api/admin/users/role-options");
  },

  /** People who may be assigned to teach a class, sorted by name (`GET /api/admin/instructors`). */
  async getInstructors(): Promise<InstructorOption[]> {
    return apiFetch("/api/admin/instructors");
  },

  async updateUser(email: string, data: Partial<AdminUser>): Promise<AdminUser> {
    return apiFetch(`/api/admin/users/${encodeURIComponent(email)}`, {
      method: "PUT",
      body: JSON.stringify(data),
    });
  },

  async createUser(data: any): Promise<AdminUser> {
    return apiFetch("/api/admin/users", {
      method: "POST",
      body: JSON.stringify(data),
    });
  },

  /** Kiểm tra file và bắt đầu tạo tài khoản trên hàng đợi; hỏi tiến độ bằng getUserImport. */
  async importUsers(file: File): Promise<UserImportStatus> {
    const formData = new FormData();
    formData.append("file", file);

    return apiFetch("/api/admin/users/import", {
      method: "POST",
      body: formData,
    });
  },

  async getUserImport(id: string): Promise<UserImportStatus> {
    return apiFetch(`/api/admin/users/import/${encodeURIComponent(id)}`);
  },

  async getClasses(): Promise<any[]> {
    return apiFetch("/api/admin/classes");
  },

  async createClass(data: any): Promise<any> {
    return apiFetch("/api/admin/classes", {
      method: "POST",
      body: JSON.stringify(data),
    });
  },

  async updateClass(id: string, data: any): Promise<any> {
    return apiFetch(`/api/admin/classes/${encodeURIComponent(id)}`, {
      method: "PUT",
      body: JSON.stringify(data),
    });
  },

  async getHealth(): Promise<ServiceHealth[]> {
    return apiFetch("/api/admin/overview/health");
  },

  async getAttention(): Promise<OverviewAttention> {
    return apiFetch("/api/admin/overview/attention");
  },

  async getUpcomingExams(): Promise<UpcomingExam[]> {
    return apiFetch("/api/admin/overview/exams");
  },

  async getActivities(): Promise<any[]> {
    return apiFetch("/api/admin/overview/activities");
  },

  async getSandbox(): Promise<SandboxSummary> {
    return apiFetch("/api/admin/sandbox");
  },

  async cleanSandbox(input: { target: "class"; classId: string; confirm: string } | { target: "orphans"; confirm: string }): Promise<{ deleted: number; failed: number; remaining: number }> {
    return apiFetch("/api/admin/sandbox/cleanup", { method: "POST", body: JSON.stringify(input) });
  }
};
