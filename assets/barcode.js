// =====================================================================
//  barcode.js — บาร์โค้ด Code 128 เป็นภาพ SVG (ไม่ต้องติดตั้งฟอนต์บาร์โค้ด)
//  ใช้กับรหัสผู้รับ CUS... บนซอง และอ่านค่ากลับจากเครื่องยิงบาร์โค้ด
// =====================================================================

// ความกว้างแท่ง/ช่องว่างของสัญลักษณ์ 0–105 (Code 128 มาตรฐาน) + stop (106)
const W = ('212222 222122 222221 121223 121322 131222 122213 122312 132212 221213 221312 231212 112232 122132 122231 113222 123122 123221 223211 221132 '
  + '221231 213212 223112 312131 311222 321122 321221 312212 322112 322211 212123 212321 232121 111323 131123 131321 112313 132113 132311 211313 '
  + '231113 231311 112133 112331 132131 113123 113321 133121 313121 211331 231131 213113 213311 213131 311123 311321 331121 312113 312311 332111 '
  + '314111 221411 431111 111224 111422 121124 121421 141122 141221 112214 112412 122114 122411 142112 142211 241211 221114 413111 241112 134111 '
  + '111242 121142 121241 114212 124112 124211 411212 421112 421211 212141 214121 412121 111143 111341 131141 114113 114311 411113 411311 113141 '
  + '114131 311141 411131 211412 211214 211232 2331112').split(' ');
const START_B = 104, START_C = 105, CODE_B = 100, CODE_C = 99;

/** Symbol values for `text` (printable ASCII): set B for letters, set C for runs of 4+ digits (shorter bars). */
export function code128Values(text) {
  const s = String(text ?? '').replace(/[^\x20-\x7e]/g, '');
  if (!s) return [];
  const out = [];
  let set = null;
  let i = 0;
  const digitsAt = (k) => { let n = 0; while (k + n < s.length && s[k + n] >= '0' && s[k + n] <= '9') n++; return n; };
  while (i < s.length) {
    const d = digitsAt(i);
    // set C pays off for 4+ digits (or 2+ when the whole rest is digits at the start)
    const useC = d >= 4 || (d >= 2 && d === s.length - i && (i === 0 || set === 'C'));
    if (useC) {
      const n = d - (d % 2);
      if (set !== 'C') { out.push(set === null ? START_C : CODE_C); set = 'C'; }
      for (let k = 0; k < n; k += 2) out.push(Number(s.slice(i + k, i + k + 2)));
      i += n;
      continue;
    }
    if (set !== 'B') { out.push(set === null ? START_B : CODE_B); set = 'B'; }
    out.push(s.charCodeAt(i) - 32);
    i++;
  }
  let sum = out[0];
  for (let k = 1; k < out.length; k++) sum += out[k] * k;
  out.push(sum % 103, 106);
  return out;
}

/** Bars as [x, width] in modules, plus the total width in modules (quiet zones not included). */
export function code128Bars(text) {
  const vals = code128Values(text);
  const bars = [];
  let x = 0;
  for (const v of vals) {
    const w = W[v];
    for (let k = 0; k < w.length; k++) {
      const n = Number(w[k]);
      if (k % 2 === 0) bars.push([x, n]);
      x += n;
    }
  }
  return { bars, modules: x };
}

/**
 * Code 128 as an inline SVG of exactly `w` × `h` millimetres (bars only — put the text under it yourself).
 * Returns '' for empty text.
 */
export function code128Svg(text, { w = 40, h = 8 } = {}) {
  const { bars, modules } = code128Bars(text);
  if (!modules) return '';
  const rects = bars.map(([x, n]) => `<rect x="${x}" y="0" width="${n}" height="1"/>`).join('');
  return `<svg class="bc-svg" xmlns="http://www.w3.org/2000/svg" width="${w}mm" height="${h}mm" viewBox="0 0 ${modules} 1" preserveAspectRatio="none" shape-rendering="crispEdges" aria-label="${String(text).replace(/[&<>"]/g, '')}"><g fill="#000">${rects}</g></svg>`;
}

// ---------------------------------------------------------------------
//  ค่าจากเครื่องยิงบาร์โค้ด: ถ้าแป้นพิมพ์ของ Windows เป็นภาษาไทยอยู่ เครื่องยิงจะพิมพ์เป็นอักษรไทย
//  (เช่น "ฉฆฏ๖๙๐๐๓๗๒๙" แทน "CUS69003729") — แปลงกลับเป็นอักษรอังกฤษตามแป้นเกษมณี
// ---------------------------------------------------------------------
const TH_KEYS = {
  // แถวตัวเลข (ไม่กด Shift / กด Shift)
  'ๅ': '1', '/': '2', '-': '3', 'ภ': '4', 'ถ': '5', 'ุ': '6', 'ึ': '7', 'ค': '8', 'ต': '9', 'จ': '0',
  '+': '1', '๑': '2', '๒': '3', '๓': '4', '๔': '5', 'ู': '6', '฿': '7', '๕': '8', '๖': '9', '๗': '0',
  // ตัวอักษร (ไม่กด Shift)
  'ๆ': 'Q', 'ไ': 'W', 'ำ': 'E', 'พ': 'R', 'ะ': 'T', 'ั': 'Y', 'ี': 'U', 'ร': 'I', 'น': 'O', 'ย': 'P',
  'ฟ': 'A', 'ห': 'S', 'ก': 'D', 'ด': 'F', 'เ': 'G', '้': 'H', '่': 'J', 'า': 'K', 'ส': 'L',
  'ผ': 'Z', 'ป': 'X', 'แ': 'C', 'อ': 'V', 'ิ': 'B', 'ื': 'N', 'ท': 'M',
  // ตัวอักษร (กด Shift = ตัวพิมพ์ใหญ่ ซึ่งเครื่องยิงใช้กับ CUS / RJ / TH / EMS)
  '๐': 'Q', '"': 'W', 'ฎ': 'E', 'ฑ': 'R', 'ธ': 'T', 'ํ': 'Y', '๊': 'U', 'ณ': 'I', 'ฯ': 'O', 'ญ': 'P',
  'ฤ': 'A', 'ฆ': 'S', 'ฏ': 'D', 'โ': 'F', 'ฌ': 'G', '็': 'H', '๋': 'J', 'ษ': 'K', 'ศ': 'L',
  '(': 'Z', ')': 'X', 'ฉ': 'C', 'ฮ': 'V', 'ฺ': 'B', '์': 'N', '?': 'M',
};

/** Clean a scanned / typed code: Thai-keyboard characters → English, upper case, no spaces. */
export function normalizeScan(raw) {
  let s = String(raw ?? '').trim();
  if (/[฀-๿]/.test(s)) s = [...s].map((c) => TH_KEYS[c] ?? c).join('');
  return s.replace(/\s+/g, '').toUpperCase();
}

// Thai keyboard (Kedmanee): the number row types ๅ / - ภ ถ ุ ึ ค ต จ and the comma key types ม
const TH_DIGITS = { 'ๅ': '1', 'ภ': '4', 'ถ': '5', 'ุ': '6', 'ึ': '7', 'ค': '8', 'ต': '9', 'จ': '0' };
const TH_SEPS = new Set(['ม', 'ใ', 'ฝ']); // , . / keys on the Thai layout

/**
 * ทะเบียนผู้ส่ง: list of letter numbers. Works with either keyboard language:
 * Thai numerals / Thai number-row keys → digits; the comma key (ม), dot (ใ), space, ; → ','.
 */
export function normalizeRefs(raw) {
  const s = String(raw ?? '');
  const thai = /[ๅภถุึคตจมใฝ๐-๙]/.test(s); // in Thai mode "/" and "-" are the 2 and 3 keys
  const out = [...s].map((c) => {
    if (c >= '๐' && c <= '๙') return String(c.charCodeAt(0) - 0x0E50);
    if (TH_DIGITS[c]) return TH_DIGITS[c];
    if (thai && c === '/') return '2';
    if (thai && c === '-') return '3';
    if (TH_SEPS.has(c) || /[\s;，、]/.test(c)) return ',';
    return c;
  }).join('');
  return out.replace(/,{2,}/g, ',').replace(/^,/, '');
}

/** Thai Post / UPU S10 item number: 2 letters + 8 digits + check digit + 2 letters (e.g. RJ310847607TH). */
export const TRACK_RE = /^[A-Z]{2}\d{9}[A-Z]{2}$/;
export function s10CheckOk(no) {
  if (!TRACK_RE.test(no)) return false;
  const d = no.slice(2, 10).split('').map(Number);
  const wts = [8, 6, 4, 2, 3, 5, 9, 7];
  let c = 11 - (d.reduce((t, n, i) => t + n * wts[i], 0) % 11);
  if (c === 10) c = 0; else if (c === 11) c = 5;
  return c === Number(no[10]);
}
