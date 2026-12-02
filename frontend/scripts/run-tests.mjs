// Chạy mọi tests/*.test.mjs lần lượt, mỗi file một tiến trình Node.
//  - File nằm trong tests/known-failing.txt bị bỏ qua (chúng chậm và đang lỗi). Thêm --include-known để chạy chúng:
//    lỗi vẫn không làm CI đỏ, còn file nào đã đạt thì được nhắc xóa khỏi danh sách.
//  - File lỗi lần đầu được chạy lại một lần (vài test phụ thuộc thời gian); đạt ở lần hai thì ghi "chập chờn".
// Dùng: node scripts/run-tests.mjs [--only=tên1,tên2] [--include-known]
import { spawn } from "node:child_process";
import { readdir, readFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const testsDir = join(root, "tests");
const TIMEOUT_MS = 120_000;

const includeKnown = process.argv.includes("--include-known");
const only = process.argv.find(arg => arg.startsWith("--only="))?.slice(7).split(",").filter(Boolean);
const names = (await readdir(testsDir)).filter(file => file.endsWith(".test.mjs")).map(file => file.slice(0, -".test.mjs".length)).sort();
const known = new Set(
  (await readFile(join(testsDir, "known-failing.txt"), "utf8").catch(() => ""))
    .split(/\r?\n/).map(line => line.replace(/#.*/, "").trim()).filter(Boolean),
);
for (const name of known) if (!names.includes(name)) console.warn(`known-failing.txt: không có tests/${name}.test.mjs`);

function run(name) {
  return new Promise(resolve => {
    const child = spawn(process.execPath, [join(testsDir, `${name}.test.mjs`)], { cwd: root, stdio: ["ignore", "pipe", "pipe"] });
    let output = "";
    const keep = chunk => { output = (output + chunk).slice(-6000); };
    child.stdout.on("data", keep);
    child.stderr.on("data", keep);
    const timer = setTimeout(() => { output += "\n[quá thời gian]"; child.kill("SIGKILL"); }, TIMEOUT_MS);
    child.on("close", code => { clearTimeout(timer); resolve({ ok: code === 0, output }); });
  });
}

const failures = [], flaky = [], nowPassing = [];
let passed = 0, knownFailed = 0;
for (const name of names.filter(item => !only || only.includes(item))) {
  if (known.has(name) && !includeKnown) { knownFailed++; console.log(`BỎ QUA ${name} (lỗi đã biết)`); continue; }
  const start = Date.now();
  let result = await run(name);
  let retried = false;
  if (!result.ok && !known.has(name)) { retried = true; result = await run(name); }
  const seconds = ((Date.now() - start) / 1000).toFixed(1);
  if (result.ok) {
    passed++;
    if (known.has(name)) nowPassing.push(name);
    if (retried) flaky.push(name);
    console.log(`ĐẠT   ${name} (${seconds}s)${retried ? "  [chập chờn: đạt ở lần chạy lại]" : ""}`);
  } else if (known.has(name)) {
    knownFailed++;
    console.log(`BỎ QUA ${name} (lỗi đã biết)`);
  } else {
    failures.push(name);
    console.log(`LỖI   ${name} (${seconds}s)\n${result.output.split("\n").filter(line => !/^\s*(▲|│|╵|~)|import\.meta|You need to set/.test(line)).slice(-25).join("\n")}\n`);
  }
}

console.log(`\nĐạt ${passed}, lỗi đã biết ${knownFailed}, lỗi mới ${failures.length}.`);
if (nowPassing.length) console.log(`Đã sửa được, hãy xóa khỏi tests/known-failing.txt: ${nowPassing.join(", ")}`);
if (flaky.length) console.log(`Chập chờn: ${flaky.join(", ")}`);
if (failures.length) { console.log(`Lỗi mới: ${failures.join(", ")}`); process.exit(1); }
