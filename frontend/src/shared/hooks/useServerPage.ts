import { useEffect, useState } from "react";

/**
 * Danh sách phân trang ở server. `filterKey` gói mọi bộ lọc và thứ tự sắp: đổi khóa thì tự về trang 1 mà
 * không tải thừa trang cũ. Trong lúc tải trang mới, trang cũ vẫn hiển thị.
 */
export function useServerPage<T extends { page: number }>(
  load: (page: number) => Promise<T>,
  filterKey: string,
  { enabled = true }: { enabled?: boolean } = {},
) {
  const [pageState, setPageState] = useState({ key: filterKey, page: 1 });
  const requested = pageState.key === filterKey ? pageState.page : 1;
  const [response, setResponse] = useState<T>();
  const [error, setError] = useState("");
  const [reloadKey, setReloadKey] = useState(0);

  useEffect(() => {
    if (!enabled) return;
    let active = true;
    load(requested)
      .then(value => {
        if (!active) return;
        setResponse(value);
        setError("");
      })
      .catch(reason => {
        if (active) setError(reason instanceof Error ? reason.message : "Could not load data.");
      });
    return () => { active = false; };
  }, [filterKey, requested, reloadKey, enabled]);

  return {
    response,
    error,
    /** Trang server thực sự trả về (đã kéo về trong phạm vi nếu danh sách ngắn lại). */
    page: response?.page ?? requested,
    setPage: (page: number) => setPageState({ key: filterKey, page }),
    reload: () => { setError(""); setReloadKey(key => key + 1); },
  };
}
