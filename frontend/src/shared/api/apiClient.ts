import { storage } from "@/shared/api/storage";

export class ApiError extends Error {
  constructor(message: string, public status: number, public data?: any) {
    super(message);
    this.name = 'ApiError';
  }
}

function translateRawMessage(msg: string): string {
  const trimmed = msg.trim();
  const errorTranslations: Record<string, string> = {
    "One or more selected classes are unavailable.": "Một hoặc nhiều lớp học đã chọn không còn khả dụng hoặc không tồn tại.",
    "End time must be after start time.": "Thời gian kết thúc phải sau thời gian bắt đầu.",
    "Each class can be selected only once.": "Mỗi lớp học chỉ có thể được chọn một lần.",
    "Only teachers can view audience counts.": "Chỉ giảng viên hoặc giáo vụ mới có quyền xem thông tin đối tượng.",
    "Only teachers can search students.": "Chỉ giảng viên hoặc giáo vụ mới có quyền tìm kiếm sinh viên.",
    "Invalid audience type.": "Hình thức đối tượng tham gia không hợp lệ.",
    "Published exam sessions need a short description and description.": "Ca thi đã công bố cần có mô tả ngắn và mô tả chi tiết.",
    "Published activities need valid start and end times.": "Hoạt động đã công bố cần có thời gian bắt đầu và kết thúc hợp lệ.",
    "All-students exam sessions cannot select classes.": "Ca thi mở cho tất cả sinh viên không thể chọn lớp học.",
    "Select at least one section for each problem.": "Hãy chọn ít nhất một phần bài làm cho từng bài toán.",
    "The uploaded file must be a CSV file.": "Tệp tải lên phải là tệp CSV.",
    "The CSV file could not be read.": "Không đọc được tệp CSV.",
    "The CSV file must include a header row.": "Tệp CSV phải có dòng tiêu đề.",
    "CSV header must include email,password,name,account_type (student|staff). Optional columns: role (role name or slug), initials,status,department.": "Dòng tiêu đề CSV phải có email,password,name,account_type (student|staff). Cột tùy chọn: role (tên hoặc slug vai trò), initials, status, department.",
    "The CSV file contains no user rows.": "Tệp CSV không có dòng người dùng nào.",
    "Problem number cannot be blank.": "Số hiệu bài toán không được để trống.",
    "Problem title cannot be blank.": "Tên bài toán không được để trống.",
    "Select at least one workspace part.": "Hãy chọn ít nhất một phần bài làm.",
    "Question IDs starting with __base_ are reserved.": "Mã câu hỏi không được bắt đầu bằng __base_.",
    "Solution IDs must be unique.": "Mã lời giải không được trùng nhau.",
    "Question ID cannot exceed 50 characters.": "Mã câu hỏi không quá 50 ký tự.",
    "Question IDs must be unique within a section.": "Mã câu hỏi trong một phần không được trùng nhau.",
    "The student is not enrolled in this class.": "Sinh viên không thuộc lớp này.",
    "The end date must be a date after or equal to the start date.": "Ngày kết thúc phải bằng hoặc sau ngày bắt đầu.",
    "The instructor must be an active account allowed to teach classes (class.teach).": "Giảng viên phải là tài khoản đang hoạt động và có quyền giảng dạy lớp (class.teach).",
    "Each student ID must identify a distinct student account.": "Mỗi mã sinh viên phải ứng với một tài khoản sinh viên riêng.",
    "The course name does not match course_id.": "Tên môn học không khớp với mã môn học.",
    "A course name or course_id is required.": "Cần nhập tên hoặc mã môn học.",
    "The term name does not match term_id.": "Tên học kỳ không khớp với mã học kỳ.",
    "A term name or term_id is required.": "Cần nhập tên hoặc mã học kỳ.",
    "Only student passwords can be reset through this endpoint.": "Chỉ đặt lại được mật khẩu của sinh viên.",
  };
  if (errorTranslations[trimmed]) return errorTranslations[trimmed];
  // Các thông báo có phần thay đổi theo ngữ cảnh.
  const disallowed = "SQL contains disallowed pattern: ";
  if (trimmed.startsWith(disallowed)) return `Script chứa mẫu không được phép: ${trimmed.slice(disallowed.length)}`;
  if (/^You do not have permission to \w+ this database library entry\.$/.test(trimmed)) return "Bạn không có quyền thao tác trên cơ sở dữ liệu này trong thư viện.";
  if (trimmed.includes("One or more selected classes are unavailable")) {
    return trimmed.replace("One or more selected classes are unavailable", "Một hoặc nhiều lớp học đã chọn không còn khả dụng hoặc không tồn tại");
  }
  return msg;
}

export function formatErrorMessage(data: any): string {
  if (!data) return "Máy chủ không thể hoàn thành yêu cầu.";
  if (typeof data === "string") {
    const trimmed = data.trim();
    if ((trimmed.startsWith("[") && trimmed.endsWith("]")) || (trimmed.startsWith("{") && trimmed.endsWith("}"))) {
      try {
        const parsed = JSON.parse(trimmed);
        return formatErrorMessage(parsed);
      } catch {
        return translateRawMessage(data);
      }
    }
    return translateRawMessage(data);
  }
  if (data?.errors && typeof data.errors === "object" && !Array.isArray(data.errors)) {
    const fieldMessages = Object.entries(data.errors)
      .flatMap(([field, msgs]) => {
        const list = Array.isArray(msgs) ? msgs : [msgs];
        return list.filter(Boolean).map((m) => `${field}: ${translateRawMessage(String(m))}`);
      });
    if (fieldMessages.length > 0) return fieldMessages.join("; ");
  }
  const detail = data?.detail ?? data;
  if (typeof detail === "string") return translateRawMessage(detail);
  if (Array.isArray(detail)) {
    return detail.map((err: any) => {
      if (typeof err === "string") return err;
      const locParts = Array.isArray(err.loc)
        ? err.loc
            .filter((p: any) => p !== "body" && p !== "[key]")
            .map((p: any) => {
              if (typeof p === "number") return `#${p + 1}`;
              const fieldMap: Record<string, string> = {
                sessions: "Ca thi",
                problems: "Bài toán",
                questionSelection: "Cấu hình câu hỏi",
                _autoRules: "Quy tắc tự động",
                _sharedQuestions: "Câu hỏi chung",
                title: "Tiêu đề",
                starts: "Giờ bắt đầu",
                ends: "Giờ kết thúc",
                exam_date: "Ngày thi",
                class_ids: "Lớp học",
                student_emails: "Sinh viên",
                room: "Phòng thi",
                capacity: "Sức chứa",
              };
              return fieldMap[p] || p;
            })
        : [];
      const loc = locParts.join(" > ");
      let msg = err.msg || "Giá trị không hợp lệ";
      if (typeof msg === "string") {
        msg = msg.replace(/^Value error,\s*/i, "");
        if (msg.includes("Input should be a valid list")) {
          msg = "Dữ liệu phải là danh sách";
        } else if (msg.includes("Input should be")) {
          msg = msg.replace("Input should be", "Giá trị phải là");
        }
        if (msg.includes("Field required")) {
          msg = "Trường này là bắt buộc";
        }
      }
      return loc ? `${loc}: ${msg}` : msg;
    }).join("; ");
  }
  if (detail && typeof detail === "object") {
    if (detail.message) return translateRawMessage(String(detail.message));
    return JSON.stringify(detail);
  }
  return "Máy chủ không thể hoàn thành yêu cầu.";
}

export async function apiFetch<T = any>(endpoint: string, options: RequestInit = {}): Promise<T> {
  const token = storage.get("sql-practice:access-token");
  
  const headers: Record<string, string> = {
    ...(options.body instanceof FormData ? {} : { "Content-Type": "application/json" }),
    ...((options.headers as any) || {}),
  };

  if (token) {
    headers["Authorization"] = `Bearer ${token}`;
  }

  const baseUrl = import.meta.env.VITE_API_URL || "";
  const fullUrl = endpoint.startsWith("http") ? endpoint : `${baseUrl}${endpoint}`;

  const response = await fetch(fullUrl, {
    credentials: "include",
    ...options,
    headers,
  });

  const isJson = response.headers.get("content-type")?.includes("application/json");
  const data = isJson ? await response.json() : await response.text();

  if (!response.ok) {
    const errorMsg = formatErrorMessage(data);
    throw new ApiError(errorMsg, response.status, data);
  }

  return data as T;
}
