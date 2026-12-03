import { useEffect, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { useAuth } from "@/app/providers/AuthContext";
import { apiFetch, ApiError } from "@/shared/api/apiClient";
import { useLanguage } from "@/shared/context/LanguageContext";
import { TranslatedText } from "@/shared/ui/TranslatedText";
import "@/styles/exam-portal.css";

type Status = { locked: boolean; violationLocked?: boolean; browserCode: string };

/** Trạng thái phiên thi trên trang đăng nhập: khi tài khoản thi bị khóa, sinh viên đọc mã trình duyệt cho giám thị. */
export function ExamAccessNotice() {
  const { t } = useLanguage();
  const { session, logout } = useAuth();
  const navigate = useNavigate();
  const [status, setStatus] = useState<Status | null>(null);
  useEffect(() => {
    if (!session?.examSessionId) { setStatus(null); return; }
    let active = true;
    let running = false;
    const refresh = async () => {
      if (running) return;
      running = true;
      try {
        const result = await apiFetch<Status>("/api/exam-auth/status");
        if (active) setStatus(result);
      } catch (e) {
        if (active && e instanceof ApiError && [401, 403].includes(e.status)) setStatus(null);
      } finally {
        running = false;
      }
    };
    void refresh();
    const timer = window.setInterval(() => void refresh(), 2500);
    return () => { active = false; clearInterval(timer); };
  }, [session?.examSessionId]);
  if (!session?.examSessionId) return null;
  return <div className="exam-login-status" role="status">
    {status ? <>
      <p><TranslatedText>{t("Session code:")}</TranslatedText> <strong>{status.browserCode || "—"}</strong></p>
      <p><TranslatedText>{status.violationLocked ? t("Bài thi đã bị khóa do vi phạm quy chế. Vui lòng liên hệ giám thị.") : status.locked ? t("A proctor needs to check this browser session.") : t("Browser session approved.")}</TranslatedText></p>
      {!status.locked && <Link className="button primary" to="/examinations"><TranslatedText>{t("Resume exam session")}</TranslatedText></Link>}
    </> : <p><TranslatedText>{t("A proctor needs to check this browser session.")}</TranslatedText> <Link to="/examinations"><TranslatedText>{t("View session status and code")}</TranslatedText></Link></p>}
    <button type="button" className="button" onClick={() => { logout(); navigate("/login", { replace: true }); }}><TranslatedText>{t("Switch account")}</TranslatedText></button>
  </div>;
}
