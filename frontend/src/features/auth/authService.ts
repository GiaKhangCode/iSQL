import { storage } from "@/shared/api/storage";
import { apiFetch } from "@/shared/api/apiClient";

export type StudentSession = {
  id: string;
  name: string;
  initials: string;
  email: string;
  /** Loại danh tính (không phải quyền): quyền và khu vực lấy từ /api/auth/permissions. */
  account_type: "student" | "staff";
  /** Tên các vai trò đang giữ, chỉ để hiển thị. */
  roles?: { id: string; name: string }[];
  examSessionId?: string | null;
};

/**
 * Chỉ là thông tin hiển thị của người dùng (không phải bí mật). Token đăng nhập nằm trong cookie HttpOnly
 * `isql_token` do máy chủ đặt: JavaScript không đọc được, trình duyệt tự gửi kèm mọi request tới /api.
 */
export const SESSION_KEY = "sql-practice:session:v1";
/** Bản cũ lưu token ở đây (dễ bị lấy qua XSS). Chỉ còn dùng để xóa token sót lại trên máy người dùng. */
export const LEGACY_TOKEN_KEY = "sql-practice:access-token";
let sessionVersion = 0;
/** Yêu cầu đăng xuất đang chạy: đăng nhập phải chờ nó xong, nếu không phản hồi đăng xuất xóa mất cookie mới. */
let pendingLogout: Promise<void> | null = null;

storage.remove(LEGACY_TOKEN_KEY);

export const validEmail = (email: string) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);

function persist(user: StudentSession) {
  sessionVersion += 1;
  storage.set(SESSION_KEY, JSON.stringify(user));
  return user;
}

export const authService = {
  async login(email: string, password: string) {
    if (!email.trim() || !password.trim())
      throw new Error("Enter an email/account and a password.");
    if (pendingLogout) await pendingLogout;
    const data = await apiFetch("/api/auth/login", {
      method: "POST",
      body: JSON.stringify({ email, password }),
    });
    return persist(data.user);
  },
  
  async requestPasswordReset(email: string) {
    await apiFetch("/api/auth/forgot-password", {
      method: "POST",
      body: JSON.stringify({ email: email.trim() }),
    });
  },

  async verifyResetOtp(email: string, otp: string) {
    await apiFetch("/api/auth/verify-otp", {
      method: "POST",
      body: JSON.stringify({ email: email.trim(), otp }),
    });
  },

  async resetPassword(email: string, otp: string, password: string) {
    await apiFetch("/api/auth/reset-password", {
      method: "POST",
      body: JSON.stringify({ email: email.trim(), otp, password }),
    });
  },

  /**
   * Xóa phiên trên trình duyệt ngay, rồi gọi máy chủ thu hồi token và xóa cookie. Lỗi mạng không chặn đăng xuất:
   * giao diện vẫn về trạng thái chưa đăng nhập.
   */
  logout(): Promise<void> {
    sessionVersion += 1;
    storage.remove(SESSION_KEY);
    storage.remove(LEGACY_TOKEN_KEY);
    const request = apiFetch("/api/auth/logout", { method: "POST" })
      .then(() => undefined, () => undefined)
      .finally(() => {
        if (pendingLogout === request) pendingLogout = null;
      });
    pendingLogout = request;
    return request;
  },

  /** Hỏi máy chủ cookie còn hợp lệ không. Chỉ hỏi khi trình duyệt nhớ đã đăng nhập, để khách không tốn một request. */
  async restoreSessionAsync(): Promise<StudentSession | null> {
    if (!authService.restoreSession()) return null;
    const version = sessionVersion;
    try {
      const user = await apiFetch("/api/auth/me");
      if (sessionVersion !== version) return null;
      storage.set(SESSION_KEY, JSON.stringify(user));
      return user;
    } catch {
      if (sessionVersion === version) void authService.logout();
      return null;
    }
  },
  
  restoreSession(): StudentSession | null {
    try {
      const value = JSON.parse(storage.get(SESSION_KEY) || "null");
      if (value && value.id) {
        return value as StudentSession;
      }
    } catch {
      /* Ignore malformed sessions. */
    }
    return null;
  }
};
