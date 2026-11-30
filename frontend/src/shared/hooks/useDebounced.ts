import { useEffect, useState } from "react";

/** Giá trị chỉ đổi sau khi người dùng ngừng gõ, để ô tìm kiếm không gọi API mỗi phím. */
export function useDebounced(value: string, delay = 300) {
  const [debounced, setDebounced] = useState(value);
  useEffect(() => {
    const timer = window.setTimeout(() => setDebounced(value), delay);
    return () => window.clearTimeout(timer);
  }, [value, delay]);
  return debounced;
}
