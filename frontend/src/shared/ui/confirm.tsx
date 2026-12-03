import { useEffect, useState, type FormEvent } from "react";
import { useLanguage } from "@/shared/context/LanguageContext";
import { TranslatedText } from "@/shared/ui/TranslatedText";
import { Dialog } from "@/shared/ui/ui";

/**
 * Popup xác nhận / nhập một dòng, dùng thay `window.confirm` và `window.prompt`.
 * Chữ truyền vào phải được dịch sẵn. Khi chưa gắn `ConfirmHost` (ví dụ dựng riêng một trang) thì dùng hộp của trình duyệt.
 */
export type ConfirmOptions = { title: string; message: string; confirmLabel?: string; danger?: boolean };
export type PromptOptions = { title: string; message: string; defaultValue?: string; minLength?: number; confirmLabel?: string };

type Request =
  | (ConfirmOptions & { kind: "confirm"; resolve: (value: boolean) => void })
  | (PromptOptions & { kind: "prompt"; resolve: (value: string | null) => void });

let open: ((request: Request) => void) | null = null;

export function confirmAction(options: ConfirmOptions): Promise<boolean> {
  const show = open;
  if (!show) return Promise.resolve(window.confirm(options.message));
  return new Promise(resolve => show({ ...options, kind: "confirm", resolve }));
}

export function promptText(options: PromptOptions): Promise<string | null> {
  const show = open;
  if (!show) return Promise.resolve(window.prompt(options.message, options.defaultValue));
  return new Promise(resolve => show({ ...options, kind: "prompt", resolve }));
}

export function ConfirmHost() {
  const { t: tr } = useLanguage("common");
  const [request, setRequest] = useState<Request | null>(null);
  const [value, setValue] = useState("");

  useEffect(() => {
    open = next => {
      setValue(next.kind === "prompt" ? next.defaultValue || "" : "");
      setRequest(next);
    };
    return () => { open = null; };
  }, []);

  if (!request) return null;

  function answer(accepted: boolean) {
    const current = request!;
    setRequest(null);
    // Trả lời sau khi popup đã đóng hẳn, để việc popup trả lại tiêu điểm và vị trí cuộn không đè lên thao tác kế tiếp.
    window.setTimeout(() => {
      if (current.kind === "confirm") current.resolve(accepted);
      else current.resolve(accepted ? value : null);
    }, 0);
  }

  const tooShort = request.kind === "prompt" && value.trim().length < (request.minLength ?? 1);
  const submit = (event: FormEvent) => {
    event.preventDefault();
    if (!tooShort) answer(true);
  };

  return <Dialog className="confirm-dialog" title={request.title} onClose={() => answer(false)}>
    <form onSubmit={submit}>
      <p className="confirm-dialog-message">{request.message}</p>
      {request.kind === "prompt" && <input className="confirm-dialog-input" autoFocus aria-label={request.message} value={value} onChange={event => setValue(event.target.value)} />}
      <div className="dialog-actions">
        <button type="button" className="button" onClick={() => answer(false)}><TranslatedText>{tr("Cancel")}</TranslatedText></button>
        <button type="submit" className={`button primary${request.kind === "confirm" && request.danger ? " confirm-danger" : ""}`} disabled={tooShort}>
          <TranslatedText>{request.confirmLabel || tr("Confirm")}</TranslatedText>
        </button>
      </div>
    </form>
  </Dialog>;
}
