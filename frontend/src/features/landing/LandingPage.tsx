import { createElement, Fragment, useLayoutEffect, useMemo, useRef, type CSSProperties, type MouseEvent, type ReactNode } from "react";
import { useNavigate } from "react-router-dom";
import { Moon, Sun } from "lucide-react";
import { useLanguage, type Language } from "@/shared/context/LanguageContext";
import { useTheme } from "@/shared/context/ThemeContext";
import { LanguageSwitch } from "@/shared/ui/LanguageSwitch";
import { TranslatedText } from "@/shared/ui/TranslatedText";
// Cùng một đoạn HTML được prerender-home.mjs chèn sẵn vào dist/home.html lúc build, để máy tìm kiếm đọc được
// nội dung mà không cần chạy JavaScript. Sửa nội dung trang giới thiệu ở file đó (bản tiếng Anh ở landing.en.ts).
import content from "./landing.vi.html?raw";
import { landingEnglish } from "./landing.en";
import "./landing.css";

// Khoảng trắng giữa các thẻ trong những phần tử này không hợp lệ với React.
const NO_TEXT_PARENTS = new Set(["table", "thead", "tbody", "tr", "ol", "ul"]);

function Preferences() {
  const { t } = useLanguage("auth");
  const { dark, toggle } = useTheme();
  return <span className="lp-prefs">
    <button type="button" className="lp-theme" aria-label={t(dark ? "Switch to light mode" : "Switch to dark mode")} onClick={event => {
      const rect = event.currentTarget.getBoundingClientRect();
      toggle({ x: rect.left + rect.width / 2, y: rect.top + rect.height / 2 });
    }}>{dark ? <Sun size={18} aria-hidden="true" /> : <Moon size={18} aria-hidden="true" />}</button>
    <LanguageSwitch />
  </span>;
}

const translate = (text: string, language: Language) => (language === "en" ? landingEnglish[text] ?? text : text);

// Thứ tự và độ trễ xuất hiện (ms), theo nhịp của trang đăng nhập.
const ENTRANCE: [selector: string, delay: number, step?: number][] = [
  [".lp-top", 0], [".lp-intro h1", 0], [".lp-intro > p", 620], [".lp-intro > .lp-actions", 760],
  [".lp-feature-text", 0], [".lp-code", 150], [".lp-compare", 150],
  [".lp-block > .lp-eyebrow", 0], [".lp-block > h2", 80], [".lp-steps li", 160, 150],
  [".lp-cta", 0], [".lp-foot", 0],
];

function useEntrance() {
  const root = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => {
    const observer = new IntersectionObserver(entries => entries.forEach(entry => {
      if (!entry.isIntersecting) return;
      observer.unobserve(entry.target);
      requestAnimationFrame(() => entry.target.classList.add("lp-in"));
    }), { threshold: .12 });
    ENTRANCE.forEach(([selector, delay, step = 0]) => root.current!.querySelectorAll<HTMLElement>(selector).forEach((element, index) => {
      // Tiêu đề chỉ cần mốc .lp-in: từng chữ tự trượt lên.
      if (element.localName !== "h1") element.classList.add("lp-enter");
      element.style.setProperty("--lp-delay", `${delay + index * step}ms`);
      observer.observe(element);
    }));
    return () => observer.disconnect();
  }, []);
  return root;
}

/** Tiêu đề lớn: mỗi chữ trượt lên từ sau một khung che, như tiêu đề ở trang đăng nhập (đổi ngôn ngữ thì thay chữ ngay). */
function headlineWords(text: string, base: number) {
  return text.split(" ").map((word, index) => <span className="lp-word" key={index}>
    <span style={{ "--lp-delay": `${base + index * 70}ms` } as CSSProperties}>{word}</span>{" "}
  </span>);
}

function toReact(node: Node, key: number, language: Language): ReactNode {
  if (node.nodeType === Node.TEXT_NODE) {
    const text = node.textContent ?? "";
    const core = text.trim().replace(/\s+/g, " ");
    if (!core) return NO_TEXT_PARENTS.has((node.parentNode as Element).localName) ? null : text;
    if (!(core in landingEnglish)) return text;
    const parent = node.parentNode as Element;
    if (parent.closest("h1")) return <Fragment key={key}>{headlineWords(translate(core, language), parent.localName === "h1" ? 300 : 510)}</Fragment>;
    return <Fragment key={key}>{/^\s/.test(text) && " "}<TranslatedText>{translate(core, language)}</TranslatedText>{/\s$/.test(text) && " "}</Fragment>;
  }
  if (node.nodeType !== Node.ELEMENT_NODE) return null;
  const element = node as Element;
  if (element.hasAttribute("data-lp-prefs")) return <Preferences key={key} />;
  const props: Record<string, unknown> = { key };
  for (const { name, value } of Array.from(element.attributes)) {
    if (name === "class") props.className = value;
    else if (name === "lang") props.lang = language;
    else props[name] = name === "aria-label" || name === "alt" ? translate(value, language) : value;
  }
  const children = Array.from(element.childNodes, (child, index) => toReact(child, index, language));
  return createElement(element.localName, props, ...(children.length ? [children] : []));
}

export function LandingPage() {
  const navigate = useNavigate();
  const { language } = useLanguage();
  const root = useEntrance();
  const source = useMemo(() => new DOMParser().parseFromString(content, "text/html").body.firstElementChild!, []);
  // Liên kết nội bộ chuyển trang trong ứng dụng, không tải lại cả trang.
  const follow = (event: MouseEvent<HTMLDivElement>) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const href = (event.target as Element).closest("a")?.getAttribute("href");
    if (!href?.startsWith("/")) return;
    event.preventDefault();
    navigate(href);
  };
  return <div ref={root} onClick={follow}>{toReact(source, 0, language)}</div>;
}
