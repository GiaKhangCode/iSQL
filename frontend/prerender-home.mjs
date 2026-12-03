import { readFileSync, writeFileSync } from 'node:fs';

const SITE_URL = 'https://isql.io.vn/';
const HOME_TITLE = 'iSQL – Luyện tập và thi thực hành SQL trực tuyến | UIT';

/**
 * Sau khi build, tạo home.html (Caddy trả file này cho đúng đường dẫn "/"): bản sao index.html có thêm thẻ SEO
 * và nội dung trang giới thiệu viết sẵn, để máy tìm kiếm đọc được mà không cần chạy JavaScript.
 * Các đường dẫn khác vẫn dùng index.html.
 */
export function prerenderHome() {
  let outDir = 'dist';
  return {
    name: 'isql-prerender-home',
    apply: 'build',
    configResolved(config) {
      outDir = `${config.root}/${config.build.outDir}`;
    },
    closeBundle() {
      const html = readFileSync(`${outDir}/index.html`, 'utf8');
      const content = readFileSync(new URL('./src/features/landing/landing.vi.html', import.meta.url), 'utf8');
      const description = /name="description"\s+content="([^"]*)"/.exec(html)?.[1] ?? '';
      const head = [
        `<link rel="canonical" href="${SITE_URL}" />`,
        `<meta property="og:type" content="website" />`,
        `<meta property="og:locale" content="vi_VN" />`,
        `<meta property="og:site_name" content="iSQL" />`,
        `<meta property="og:title" content="${HOME_TITLE}" />`,
        `<meta property="og:description" content="${description}" />`,
        `<meta property="og:url" content="${SITE_URL}" />`,
        `<meta property="og:image" content="${SITE_URL}landing/workspace.webp" />`,
        `<meta property="og:image:width" content="2560" />`,
        `<meta property="og:image:height" content="1560" />`,
        `<script type="application/ld+json">${JSON.stringify({ '@context': 'https://schema.org', '@type': 'WebSite', name: 'iSQL', url: SITE_URL })}</script>`,
        // Người đã đăng nhập sẽ được chuyển vào khu vực của mình: không cho trang giới thiệu viết sẵn chớp lên.
        `<script>try{if(localStorage.getItem("sql-practice:session:v1"))document.documentElement.classList.add("has-session")}catch(e){}</script>`,
        // Đặt giao diện sáng/tối đã chọn ngay từ đầu để trang viết sẵn không đổi màu sau khi React chạy.
        `<script>try{document.documentElement.dataset.theme=localStorage.getItem("sql-practice:theme")==="dark"?"dark":"light"}catch(e){}</script>`,
        `<style>.has-session #root>.landing{visibility:hidden}</style>`,
        // Có JavaScript thì giấu bản viết sẵn để hiệu ứng xuất hiện không bị chớp; nếu mã ứng dụng không tải được thì hiện lại sau 3 giây.
        `<script>document.documentElement.classList.add("js")</script>`,
        `<style>.js #root>.landing{animation:isql-static 0s 3s both}@keyframes isql-static{from,to{visibility:visible}}.js #root>.landing{visibility:hidden}</style>`,
      ].join('\n    ');
      const replaceOnce = (source, search, value) => {
        if (!source.includes(search)) throw new Error(`prerenderHome: không tìm thấy ${search} trong index.html`);
        return source.replace(search, () => value);
      };
      let home = replaceOnce(html, '<title>iSQL</title>', `<title>${HOME_TITLE}</title>`);
      home = replaceOnce(home, '</head>', `  ${head}\n  </head>`);
      home = replaceOnce(home, '<div id="root"></div>', `<div id="root">${content}</div>`);
      writeFileSync(`${outDir}/home.html`, home);
    },
  };
}
