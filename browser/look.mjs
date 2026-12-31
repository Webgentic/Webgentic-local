// Looks at pages of one website: pictures of what a visitor sees, and facts about them.
//
// Reads one JSON job, one line on stdin, and writes one JSON object per line on stdout, and
// nothing else there. Whoever started it keeps stdin open: once that closes, nobody waits for the
// pictures any more, and it stops. It takes no arguments, so that the sudo rule which starts it can name it exactly.
// It never clicks or types: it opens a page, reads it and scrolls it.
//
// It does not trust the pages. The main frame stays on the job's own site, nothing is
// downloaded, no permission is given, dialogs are dismissed and everything is closed at the end.
import { lookup } from 'node:dns';
import { existsSync, mkdtempSync, rmSync } from 'node:fs';
import { createServer, request as ask } from 'node:http';
import { connect, isIP } from 'node:net';
import { networkInterfaces, tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));

const VIEWS = {
  desktop: { width: 1440, height: 900, scale: 1, mobile: false },
  phone: { width: 390, height: 844, scale: 2, mobile: true },
};
const PAGE_MS = 45000;
const MAX_HEIGHT = 8000;
// What one picture may weigh. A phone picture is scaled down before its quality is lowered.
const PICTURE = {
  phone: { bytes: 400 * 1024 - 1, tries: [['device', 72], ['css', 72], ['css', 55], ['css', 40], ['css', 28]] },
  desktop: { bytes: 2900 * 1024, tries: [['css', 72], ['css', 55], ['css', 40]] },
};

// A title or a line cut in the middle of an emoji leaves half a character, which PHP refuses.
const LONE = /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/g;

function say(object) {
  process.stdout.write(JSON.stringify(object, (key, value) => (typeof value === 'string' ? value.replace(LONE, '\uFFFD') : value)) + '\n');
}

function reason(error) {
  return String((error && error.message) || error).replace(/\u001b\[[0-9;]*m/g, '').slice(0, 3000);
}

// Called when stdin closes after the job was read.
let left = () => {};

function readJob() {
  return new Promise((done, fail) => {
    let text = '';
    let read = false;
    const take = () => {
      read = true;

      try {
        done(JSON.parse(text));
      } catch (error) {
        fail(error);
      }
    };

    process.stdin.setEncoding('utf8');
    process.stdin.on('data', (chunk) => {
      if (read) return;

      text += chunk;

      if (chunk.includes('\n')) {
        take();
      } else if (text.length > 20e6) {
        read = true;
        fail(new Error('The job is too big.'));
      }
    });
    // A job with no end of line, from a pipe or a file that is simply over, is a job too.
    process.stdin.on('end', () => (read ? left() : take()));
    process.stdin.on('error', () => (read ? left() : fail(new Error('The job could not be read.'))));
  });
}

// The same website: http or https, its host or the www. twin, and the same port.
function sameSite(url, site) {
  const bare = (one) => one.hostname.toLowerCase().replace(/^www\./, '');

  return (url.protocol === 'http:' || url.protocol === 'https:') && bare(url) === bare(site) && url.port === site.port;
}

// An address that only means something from inside the server or its network. URL has already
// written every spelling of an IPv4 address as four numbers.
function privateHost(hostname) {
  const host = hostname.toLowerCase().replace(/^\[|\]$/g, '').replace(/\.$/, '');

  if (host === 'localhost' || host.endsWith('.localhost') || host.endsWith('.internal')) return true;
  // "::" also begins an IPv4 address written as one of IPv6; 64:ff9b: and 2002: carry one inside.
  if (/^(::|f[cdf][0-9a-f]{2}:|fe[89a-f][0-9a-f]:|64:ff9b:|2002:)/.test(host)) return true;

  const four = host.match(/^(\d+)\.(\d+)\.\d+\.\d+$/);

  if (!four) return false;

  const a = Number(four[1]);
  const b = Number(four[2]);

  return a === 0 || a === 10 || a === 127 || (a === 100 && b >= 64 && b <= 127) || (a === 169 && b === 254)
    || (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168) || (a === 198 && (b === 18 || b === 19)) || a >= 224;
}

// The one way out for Chrome: a proxy on this computer that every frame and socket goes through,
// whatever the page does. A name is looked up once, here, and the connection goes to the very
// address that was judged, so a name that changes where it leads gains nothing. Refused: addresses
// inside the server or its network, and the server's own public ones, where a service may answer
// what a firewall keeps from the world. The one thing inside that may be reached is the website
// itself: the addresses its name has when the work begins, on the ports a website has.
async function startGate(site) {
  const plain = (name) => name.toLowerCase().replace(/^\[|\]$/g, '').replace(/\.$/, '');
  const mine = new Set(Object.values(networkInterfaces()).flat().map((one) => one.address.toLowerCase()));
  const bare = plain(site.hostname).replace(/^www\./, '');
  const ports = [80, 443, Number(site.port) || 443];
  const home = new Set(await new Promise((done) => {
    lookup(plain(site.hostname), { all: true }, (error, all) => done(error ? [] : all.map((one) => one.address.toLowerCase())));
  }));

  const dial = (hostname, port, refuse) => {
    const host = plain(hostname);
    const own = (host === bare || host.endsWith('.' + bare)) && ports.includes(port);
    const inside = (address) => (privateHost(address) || mine.has(address.toLowerCase())) && !(own && home.has(address.toLowerCase()));

    // A number is not looked up, so it is judged here; and so is a name that says itself where it leads.
    if ((isIP(host) ? inside(host) : privateHost(host) && !own) || !(port > 0 && port < 65536)) {
      refuse();

      return null;
    }

    const socket = connect({
      host, port, autoSelectFamily: true, autoSelectFamilyAttemptTimeout: 3000,
      lookup: (name, options, done) => lookup(name, { ...options, all: true }, (error, all) => {
        if (error || !all.length || all.some((one) => inside(one.address))) {
          done(error || new Error('It leads inside the server.'));
        } else if (options.all) {
          done(null, all);
        } else {
          done(null, all[0].address, all[0].family);
        }
      }),
    });
    socket.on('error', refuse);

    return socket;
  };

  const gate = createServer((asked, answer) => {
    const refuse = () => (answer.headersSent ? answer.destroy() : answer.writeHead(403).end());
    const url = URL.canParse(asked.url) ? new URL(asked.url) : null;

    // Only whole addresses are asked of a proxy.
    if (!url || url.protocol !== 'http:') {
      refuse();

      return;
    }

    const socket = dial(url.hostname, Number(url.port) || 80, refuse);

    if (!socket) return;

    const headers = { ...asked.headers, connection: 'close' };
    delete headers['proxy-connection'];
    const onward = ask({ createConnection: () => socket, method: asked.method, path: url.pathname + url.search, headers }, (back) => {
      // What a stranger's server sends may be no answer at all, or end half way.
      try {
        answer.writeHead(back.statusCode, back.statusMessage, back.rawHeaders);
      } catch {
        socket.destroy();
        refuse();

        return;
      }

      back.on('error', () => answer.destroy());
      back.on('close', () => back.complete || answer.destroy());
      back.pipe(answer);
    });
    onward.on('error', refuse);
    answer.on('close', () => socket.destroy());
    asked.pipe(onward);
  });

  // https and web sockets, of any frame: a tunnel to one host and port.
  gate.on('connect', (asked, chrome, head) => {
    const [, host, port] = asked.url.match(/^(.+):(\d+)$/) || ['', '', '0'];
    let open = false;
    const socket = dial(host, Number(port), () => (open ? chrome.destroy() : chrome.end('HTTP/1.1 403 Forbidden\r\n\r\n')));
    chrome.on('error', () => chrome.destroy());

    if (!socket) return;

    chrome.on('close', () => socket.destroy());
    socket.once('connect', () => {
      open = true;
      chrome.write('HTTP/1.1 200 OK\r\n\r\n');
      socket.write(head);
      socket.pipe(chrome);
      chrome.pipe(socket);
      socket.on('close', () => chrome.destroy());
    });
  });

  return new Promise((done, fail) => {
    gate.on('error', fail);
    gate.listen(0, '127.0.0.1', () => done(gate.address().port));
    gate.unref();
  });
}

// Runs in the page before anything else does, to hear what the browser measures.
function measureFromStart() {
  if (window !== window.top) return;

  const seen = { lcp: null, lcpElement: null, lcpUrl: '', cls: 0, moved: new Map(), long: [] };
  Object.defineProperty(window, '__webgenticMeasures', { value: seen });

  const watch = (type, take) => {
    try {
      new PerformanceObserver((list) => list.getEntries().forEach(take)).observe({ type, buffered: true });
    } catch (error) { /* A browser without this measure leaves it empty. */ }
  };

  watch('largest-contentful-paint', (entry) => {
    seen.lcp = entry.startTime;
    seen.lcpElement = entry.element;
    seen.lcpUrl = entry.url;
  });

  // Layout shift as it is scored: the worst run of shifts less than a second apart, 5 s at most.
  let run = 0;
  let first = 0;
  let last = 0;
  watch('layout-shift', (entry) => {
    if (entry.hadRecentInput) return;
    if (run && (entry.startTime - last > 1000 || entry.startTime - first > 5000)) run = 0;
    if (!run) first = entry.startTime;
    run += entry.value;
    last = entry.startTime;
    seen.cls = Math.max(seen.cls, run);
    (entry.sources || []).forEach((source) => {
      if (source.node && source.node.nodeType === 1) seen.moved.set(source.node, (seen.moved.get(source.node) || 0) + entry.value);
    });
  });

  watch('longtask', (entry) => seen.long.push([entry.startTime, entry.duration]));
}

// Runs in the page: what was measured while it loaded.
function measures() {
  const seen = window.__webgenticMeasures;
  const nav = performance.getEntriesByType('navigation')[0];
  const paint = performance.getEntriesByName('first-contentful-paint')[0];
  const ms = (value) => (value > 0 ? Math.round(value) : null);
  const selector = (element) => {
    const parts = [];

    for (let node = element; node && node.nodeType === 1 && parts.length < 4; node = node.parentElement) {
      if (node.id && /^[A-Za-z][\w-]*$/.test(node.id)) {
        parts.unshift(node.localName + '#' + node.id);
        break;
      }

      const classes = [...node.classList].filter((name) => /^[A-Za-z_-][\w-]*$/.test(name)).slice(0, 2);
      parts.unshift(node.localName + classes.map((name) => '.' + name).join(''));
    }

    return parts.join(' > ');
  };
  const el = seen && seen.lcpElement;
  const fcp = paint ? paint.startTime : 0;

  return {
    ttfb: nav ? ms(nav.responseStart) : null,
    fcp: ms(fcp),
    lcp: seen ? ms(seen.lcp) : null,
    lcp_element: el ? {
      selector: selector(el),
      text: (el.innerText || el.getAttribute('alt') || '').replace(/\s+/g, ' ').trim().slice(0, 200),
      src: String(seen.lcpUrl || el.currentSrc || el.src || '').slice(0, 500),
    } : null,
    cls: seen ? Math.round(seen.cls * 1000) / 1000 : null,
    cls_from: seen ? [...seen.moved].sort((a, b) => b[1] - a[1]).slice(0, 5).map(([node]) => selector(node)) : [],
    tbt: seen && fcp ? Math.round(seen.long.reduce((sum, [start, took]) => sum + (start + took > fcp ? Math.max(0, took - 50) : 0), 0)) : null,
    dom_ready: nav ? ms(nav.domContentLoadedEventEnd) : null,
    loaded: nav ? ms(nav.loadEventEnd) : null,
  };
}

// Runs in the page: what is drawn, and what a visitor can read and press. The dock of this
// product and the WordPress admin bar are not part of the website, so they are left out.
function collect({ view }) {
  const OURS = '[data-webgentic], #wpadminbar';
  const vw = document.documentElement.clientWidth;
  const vh = window.innerHeight;
  const clean = (text, max) => String(text || '').replace(/\s+/g, ' ').trim().slice(0, max);
  const body = document.body || document.documentElement;
  const all = [body, ...body.querySelectorAll('*')].slice(0, 8000)
    .filter((el) => !el.closest(OURS) && !['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEMPLATE'].includes(el.tagName));
  const styles = new Map();
  const style = (el) => {
    if (!styles.has(el)) styles.set(el, getComputedStyle(el));

    return styles.get(el);
  };
  // Drawn: not hidden, not of no size, and not pushed off the top or the side.
  const drawn = (rect) => rect.width > 1 && rect.height > 1 && rect.right > 0 && rect.left < vw && rect.bottom + scrollY > 0;
  const seen = (el) => el.checkVisibility({ opacityProperty: true, visibilityProperty: true, checkOpacity: true, checkVisibilityCSS: true })
    && drawn(el.getBoundingClientRect());
  const selector = (element) => {
    const parts = [];

    for (let node = element; node && node.nodeType === 1 && parts.length < 4; node = node.parentElement) {
      if (node.id && /^[A-Za-z][\w-]*$/.test(node.id)) {
        parts.unshift(node.localName + '#' + node.id);
        break;
      }

      const classes = [...node.classList].filter((name) => /^[A-Za-z_-][\w-]*$/.test(name)).slice(0, 2);
      parts.unshift(node.localName + classes.map((name) => '.' + name).join(''));
    }

    return parts.join(' > ');
  };

  // Colours. Anything a browser can write that is not rgb() is painted on a pixel and read back.
  const canvas = document.createElement('canvas');
  canvas.width = canvas.height = 1;
  const paint = canvas.getContext('2d', { willReadFrequently: true });
  const known = new Map();
  const rgba = (css) => {
    if (!known.has(css)) {
      const plain = css.match(/^rgba?\((\d+), (\d+), (\d+)(?:, ([\d.]+))?\)$/);

      if (plain) {
        known.set(css, [Number(plain[1]), Number(plain[2]), Number(plain[3]), plain[4] === undefined ? 1 : Number(plain[4])]);
      } else {
        paint.clearRect(0, 0, 1, 1);
        paint.fillStyle = 'rgba(0, 0, 0, 0)';
        paint.fillStyle = css;
        paint.fillRect(0, 0, 1, 1);
        const pixel = paint.getImageData(0, 0, 1, 1).data;
        known.set(css, [pixel[0], pixel[1], pixel[2], pixel[3] / 255]);
      }
    }

    return known.get(css);
  };
  const hex = (colour) => '#' + colour.slice(0, 3).map((n) => Math.round(n).toString(16).padStart(2, '0')).join('');
  const over = (top, under) => [0, 1, 2].map((i) => top[i] * top[3] + under[i] * (1 - top[3])).concat(1);
  const light = (colour) => colour.slice(0, 3).map((n) => {
    const part = n / 255;

    return part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4;
  }).reduce((sum, part, i) => sum + part * [0.2126, 0.7152, 0.0722][i], 0);
  const filled = (el) => rgba(style(el).backgroundColor)[3] > 0.5 || style(el).backgroundImage !== 'none';
  const isButton = (el) => el.matches('button, input[type=submit], input[type=button], [role=button]')
    || (el.localName === 'a' && (filled(el) || parseFloat(style(el).borderTopWidth) >= 1)
      && parseFloat(style(el).paddingTop) + parseFloat(style(el).paddingLeft) >= 10);

  // Pictures that text may lie over, so that no contrast is claimed there.
  const behind = all.filter((el) => ['IMG', 'VIDEO', 'CANVAS'].includes(el.tagName) || (el !== body && style(el).backgroundImage !== 'none'))
    .filter(seen).map((el) => ({ el, rect: el.getBoundingClientRect() }));

  const fonts = new Map();
  const colours = new Map();
  const tally = (role, colour, area) => {
    const key = role + ' ' + hex(colour);
    colours.set(key, (colours.get(key) || 0) + area);
  };
  const faint = new Map();
  const range = document.createRange();

  for (const el of all) {
    let area = 0;
    let box = null;
    let words = '';

    for (const node of el.childNodes) {
      if (node.nodeType !== 3 || !node.textContent.trim()) continue;
      range.selectNodeContents(node);

      for (const rect of range.getClientRects()) {
        if (!drawn(rect)) continue;
        area += rect.width * rect.height;
        box = box || rect;
      }

      words += node.textContent;
    }

    if (!area || !seen(el)) continue;

    const s = style(el);
    const family = s.fontFamily.split(',')[0].trim().replace(/^["']|["']$/g, '');
    const size = Math.round(parseFloat(s.fontSize));
    const font = fonts.get(family) || { area: 0, sizes: new Map() };
    font.area += area;
    font.sizes.set(size, (font.sizes.get(size) || 0) + area);
    fonts.set(family, font);

    const colour = rgba(s.color);
    const button = el.closest('button, [role=button], a');

    if (!button || !isButton(button)) tally(el.closest('a[href]') ? 'link' : 'text', colour, area);

    // Contrast, against the nearest background that lets nothing through.
    if (el.closest('button:disabled, [aria-disabled=true]')) continue;

    let background = null;
    let onPicture = false;
    const layers = [];

    for (let node = el; node; node = node.parentElement) {
      if (style(node).backgroundImage !== 'none') {
        onPicture = true;
        break;
      }

      const c = rgba(style(node).backgroundColor);

      if (c[3] >= 0.99) {
        background = c;
        break;
      }

      if (c[3] > 0) layers.push(c);
    }

    const x = box.left + box.width / 2;
    const y = box.top + box.height / 2;

    if (onPicture || behind.some((one) => !el.contains(one.el) && !one.el.contains(el)
      && x >= one.rect.left && x <= one.rect.right && y >= one.rect.top && y <= one.rect.bottom)) continue;

    background = layers.reduceRight((under, layer) => over(layer, under), background || [255, 255, 255, 1]);
    const front = over(colour, background);
    const [high, low] = [light(front), light(background)].sort((a, b) => b - a);
    const ratio = (high + 0.05) / (low + 0.05);
    const large = size >= 24 || (size >= 18.66 && Number(s.fontWeight) >= 700);

    // Text of exactly its background's colour is hidden on purpose, or sits on a box that is
    // not its parent: neither is a contrast to report.
    if (ratio >= (large ? 3 : 4.5) || ratio < 1.05) continue;

    const key = hex(front) + hex(background) + size;

    if (!faint.has(key)) faint.set(key, { text: clean(words, 80), ratio: Math.round(ratio * 100) / 100, colour: hex(front), background: hex(background), size });
  }

  // Backgrounds by the area of each that shows: what a box covers of another is taken from it.
  const boxes = new Map();
  const page = [body, document.documentElement].map((el) => rgba(style(el).backgroundColor)).find((c) => c[3] > 0.5) || [255, 255, 255, 1];
  boxes.set(body, { colour: page, role: 'background', area: vw * Math.max(vh, document.documentElement.scrollHeight) });

  for (const el of all) {
    if (el === body) continue;
    const colour = rgba(style(el).backgroundColor);

    if (colour[3] < 0.5 || !seen(el)) continue;
    const rect = el.getBoundingClientRect();
    const area = Math.max(0, Math.min(rect.right, vw) - Math.max(rect.left, 0)) * rect.height;

    if (!area) continue;
    boxes.set(el, { colour, role: isButton(el) ? 'button' : 'background', area });
    let under = el.parentElement;

    while (under && !boxes.has(under)) under = under.parentElement;
    const below = boxes.get(under || body);

    if (below) below.covered = (below.covered || 0) + area;
  }

  for (const one of boxes.values()) {
    const area = one.role === 'button' ? one.area : Math.max(0, one.area - (one.covered || 0));

    if (area) tally(one.role, one.colour, area);
  }

  const totals = {};

  for (const [key, area] of colours) totals[key.split(' ')[0]] = (totals[key.split(' ')[0]] || 0) + area;

  const share = (area, total) => Math.round((area / total) * 1000) / 1000;
  const design = {
    fonts: [...fonts].sort((a, b) => b[1].area - a[1].area).slice(0, 6).map(([family, font]) => ({
      family: family.slice(0, 80),
      share: share(font.area, [...fonts.values()].reduce((sum, one) => sum + one.area, 0)),
      sizes: [...font.sizes].sort((a, b) => b[1] - a[1]).slice(0, 6).map(([size]) => size).sort((a, b) => a - b),
    })),
    colours: Object.entries({ text: 6, background: 6, button: 4, link: 4 }).flatMap(([role, most]) => [...colours]
      .filter(([key]) => key.startsWith(role + ' '))
      .sort((a, b) => b[1] - a[1])
      .slice(0, most)
      .map(([key, area]) => ({ hex: key.split(' ')[1], role, share: share(area, totals[role]) }))
      .filter((one) => one.share > 0)),
  };

  const pick = (query) => [...document.querySelectorAll(query)].filter((el) => !el.closest(OURS));
  const name = (el) => clean(el.innerText || el.value || el.getAttribute('aria-label')
    || (el.querySelector('img[alt]') || {}).alt || el.title, 120);

  const headings = pick('h1, h2, h3, h4, h5, h6').filter(seen)
    .map((el) => ({ level: Number(el.tagName[1]), text: clean(el.innerText, 200) })).filter((one) => one.text).slice(0, 40);

  const pressable = pick('a[href], button, input[type=submit], input[type=button], [role=button]').filter(seen);
  const actions = pressable.map((el) => {
    const rect = el.getBoundingClientRect();
    const href = el.localName === 'a' && !/^\s*javascript:/i.test(el.href) ? String(el.href).slice(0, 500) : '';

    return {
      text: name(el), href, y: Math.round(rect.top + scrollY), w: Math.round(rect.width), h: Math.round(rect.height),
      kind: isButton(el) ? 'button' : 'link', above_fold: rect.top + scrollY < vh,
    };
  }).filter((one) => one.text)
    // Buttons first, so that a long menu cannot push them out of the list.
    .sort((a, b) => (a.kind === b.kind ? a.y - b.y : a.kind === 'button' ? -1 : 1)).slice(0, 30).sort((a, b) => a.y - b.y);

  const forms = pick('form').filter(seen).slice(0, 6).map((form) => {
    const fields = [...form.querySelectorAll('input, select, textarea')]
      .filter((el) => !['hidden', 'submit', 'button', 'image', 'reset'].includes(el.type) && seen(el)).slice(0, 30);
    const submit = form.querySelector('[type=submit], button:not([type=button]):not([type=reset])');

    // Names and labels only. What somebody typed is never read.
    return {
      action: String(form.getAttribute('action') === null ? '' : new URL(form.getAttribute('action'), location.href)).slice(0, 500),
      fields: fields.map((el) => ({
        name: clean(el.getAttribute('name'), 80),
        type: el.localName === 'input' ? el.type : el.localName,
        label: clean((el.labels && el.labels[0] && el.labels[0].innerText) || el.getAttribute('aria-label') || el.placeholder, 120),
        required: el.required || el.getAttribute('aria-required') === 'true',
      })),
      submit: submit ? name(submit) : '',
    };
  });

  // Under 24 px either way is too small to hit (WCAG 2.2). A link inside a sentence is excused.
  const small = view !== 'phone' ? [] : pick('a[href], button, input, select, textarea, [role=button], summary')
    .filter((el) => el.type !== 'hidden' && seen(el))
    .filter((el) => !(el.localName === 'a' && style(el).display === 'inline'
      && clean([...el.parentElement.childNodes].filter((node) => node.nodeType === 3).map((node) => node.textContent).join(' '), 400).length > 20))
    .map((el) => {
      const hit = ['checkbox', 'radio'].includes(el.type) && el.labels && el.labels[0] ? el.labels[0] : el;
      const rect = hit.getBoundingClientRect();

      return { text: name(el) || selector(el), w: Math.round(rect.width), h: Math.round(rect.height) };
    }).filter((one) => one.w < 24 || one.h < 24).slice(0, 15);

  const noAlt = pick('img:not([alt])').filter((el) => el.getAttribute('src') && !(el.width <= 2 && el.height <= 2))
    .map((el) => String(el.currentSrc || el.src).slice(0, 500)).slice(0, 20);

  // What is wider than the screen: the element that sticks out furthest and is not inside
  // something that cuts it off or scrolls by itself.
  let sideways = '';

  if (Math.max(document.documentElement.scrollWidth, body.scrollWidth) > vw + 1) {
    const cut = (el) => {
      for (let node = el.parentElement; node && node !== body && node !== document.documentElement; node = node.parentElement) {
        if (style(node).overflowX !== 'visible' && node.getBoundingClientRect().right <= vw + 1) return true;
      }

      return false;
    };
    let far = vw + 1;
    let worst = null;

    for (const el of all) {
      const rect = el.getBoundingClientRect();

      if (el !== body && rect.width && rect.right + scrollX > far && !cut(el)) {
        far = rect.right + scrollX;
        worst = el;
      }
    }

    sideways = worst ? selector(worst) : 'html';
  }

  const hidden = [...document.querySelectorAll(OURS)].map((el) => [el, el.style.getPropertyValue('display'), el.style.getPropertyPriority('display')]);
  hidden.forEach(([el]) => el.style.setProperty('display', 'none', 'important'));
  const text = String(body.innerText || '').replace(/[ \t]+/g, ' ').replace(/\n\s*\n+/g, '\n').trim().slice(0, 6000);
  hidden.forEach(([el, was, priority]) => el.style.setProperty('display', was, priority));

  const first = [];
  const walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT);

  for (let node = walker.nextNode(), length = 0; node && length < 2000; node = walker.nextNode()) {
    const parent = node.parentElement;

    if (!node.textContent.trim() || parent.closest(OURS) || ['SCRIPT', 'STYLE', 'NOSCRIPT'].includes(parent.tagName) || !seen(parent)) continue;
    range.selectNodeContents(node);

    if ([...range.getClientRects()].some((rect) => rect.top < vh && rect.bottom > 0 && rect.left < vw && rect.right > 0)) {
      const words = clean(node.textContent, 300);
      first.push(words);
      length += words.length + 1;
    }
  }

  const links = pick('a[href]').map((el) => el.href).filter((href) => /^https?:/i.test(href));
  const contact = (scheme, pattern) => [...new Set(pick('a[href^="' + scheme + '"]')
    .map((el) => clean(el.getAttribute('href').slice(scheme.length).split('?')[0].replace(/%20/g, ' '), 100))
    .concat(text.match(pattern) || []).map((one) => one.trim()).filter(Boolean))].slice(0, 10);
  const meta = (name) => clean((document.querySelector('meta[name="' + name + '" i]') || {}).content, 500);

  return {
    title: clean(document.title, 300),
    description: meta('description'),
    canonical: String((document.querySelector('link[rel="canonical" i]') || {}).href || '').slice(0, 500),
    lang: clean(document.documentElement.lang, 35),
    viewport_meta: meta('viewport'),
    // The draft the website says it rendered this page from, when it did.
    preview: meta('webgentic-preview').slice(0, 20),
    design,
    headings,
    actions,
    forms,
    small_targets: small,
    low_contrast: [...faint.values()].sort((a, b) => a.ratio - b.ratio).slice(0, 15),
    no_alt: noAlt,
    sideways,
    text,
    first_screen_text: first.join(' ').slice(0, 2000),
    contacts: {
      phones: contact('tel:', /(?:\+\d{1,3}[ -]?|\b0)(?:\(?\d\)?[ -]?){8,11}\d\b/g),
      emails: contact('mailto:', /[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi),
    },
    hrefs: links,
    images: pick('img').filter((el) => el.currentSrc && seen(el)).map((el) => {
      const rect = el.getBoundingClientRect();

      return { src: el.currentSrc, natural: [el.naturalWidth, el.naturalHeight], shown: [Math.round(rect.width), Math.round(rect.height)], lazy: el.loading === 'lazy' };
    }),
    blocking: performance.getEntriesByType('resource').filter((entry) => entry.renderBlockingStatus === 'blocking').map((entry) => entry.name),
  };
}

// What the page cost to fetch, from what the browser saw go by.
function weigh(records, facts, site, density) {
  const groups = { stylesheet: 'style', script: 'script', image: 'image', font: 'font', document: 'document' };
  const weight = {
    bytes: 0, requests: records.length,
    by_type: { image: 0, script: 0, style: 0, font: 0, document: 0, other: 0 },
    heaviest: [], oversized: [], third_parties: [], uncached: 0, uncompressed: 0,
  };
  const elsewhere = new Map();
  const blocking = new Set(facts.blocking);

  for (const one of records) {
    weight.bytes += one.bytes;
    weight.by_type[groups[one.type] || 'other'] += one.bytes;
    let url = null;

    try {
      url = new URL(one.url);
    } catch (error) { /* data: and the like have no host. */ }

    if (url && /^https?:$/.test(url.protocol) && !sameSite(url, site)) {
      const host = elsewhere.get(url.host) || { host: url.host, bytes: 0, requests: 0 };
      host.bytes += one.bytes;
      host.requests += 1;
      elsewhere.set(url.host, host);
    }

    const maxAge = /max-age=(\d+)/.exec(one.cache);

    if (['stylesheet', 'script', 'image', 'font'].includes(one.type) && (/no-store|no-cache/.test(one.cache) || !(maxAge ? Number(maxAge[1]) > 0 : one.expires))) weight.uncached += 1;
    if (one.body > 1024 && !one.encoding && /text\/|javascript|json|xml|svg/.test(one.mime)) weight.uncompressed += 1;
  }

  weight.heaviest = [...records].sort((a, b) => b.bytes - a.bytes).slice(0, 10)
    .map((one) => ({ url: one.url.slice(0, 500), type: groups[one.type] || 'other', bytes: one.bytes, ms: one.ms, blocking: blocking.has(one.url) }));
  weight.third_parties = [...elsewhere.values()].sort((a, b) => b.bytes - a.bytes).slice(0, 10);

  const found = new Map(records.map((one) => [one.url, one]));
  // Larger than it is shown by half as much again, after the screen's own density.
  // A picture shown twice is judged at the larger of the two.
  const largest = new Map();

  for (const image of facts.images) {
    const other = largest.get(image.src);

    if (!other || image.shown[0] * image.shown[1] > other.shown[0] * other.shown[1]) largest.set(image.src, image);
  }

  weight.oversized = [...largest.values()].map((image) => {
    const record = found.get(image.src) || { bytes: 0, mime: '' };

    return {
      src: image.src.slice(0, 500), bytes: record.bytes, natural: image.natural, shown: image.shown, lazy: image.lazy,
      format: (record.mime.split(';')[0].split('/')[1] || '').replace('svg+xml', 'svg'),
    };
  }).filter((image) => image.format !== 'svg' && image.bytes >= 20000
    && (image.natural[0] > image.shown[0] * density * 1.5 || image.natural[1] > image.shown[1] * density * 1.5 || image.bytes > 300000))
    .sort((a, b) => b.bytes - a.bytes).slice(0, 10);

  return weight;
}

// The site's own links that lead nowhere. Only plain addresses are asked for: a query string
// or a word such as "logout" may do something when it is opened.
async function brokenLinks(context, hrefs, site) {
  const risky = /log-?out|sign-?out|cart|basket|checkout|wp-admin|wp-login|admin|delete|remove|unsubscribe|download/i;
  const ask = [...new Set(hrefs.map((href) => {
    const url = new URL(href);
    url.hash = '';

    return sameSite(url, site) && !url.search && !risky.test(url.pathname) ? url.href : '';
  }).filter(Boolean))].slice(0, 20);
  const broken = [];
  const until = Date.now() + 6000;

  await Promise.all([0, 1, 2, 3].map(async () => {
    while (ask.length && Date.now() < until) {
      const url = ask.shift();

      try {
        const options = { maxRedirects: 0, timeout: 3000 };
        let status = (await context.request.head(url, options)).status();

        // Some servers answer a HEAD with "not found" for a page that is there.
        if (status === 404 || status === 405) status = (await context.request.get(url, options)).status();
        if (status === 404 || status === 410 || status >= 500) broken.push({ url: url.slice(0, 500), status });
      } catch (error) { /* No answer in time says nothing about the link. */ }
    }
  }));

  return broken;
}

async function picture(page, view, full) {
  const height = full ? await page.evaluate((most) => Math.min(most, Math.max(window.innerHeight,
    document.documentElement.scrollHeight, document.body ? document.body.scrollHeight : 0)), MAX_HEIGHT) : 0;
  let data = null;

  for (const [scale, quality] of PICTURE[view].tries) {
    // The product's own dock and the admin bar are not the website, so they are not in its picture.
    const style = '[data-webgentic], #wpadminbar { display: none !important; }';
    const options = { type: 'jpeg', quality, scale, style, animations: 'disabled', timeout: 20000 };

    if (full) {
      options.fullPage = true;
      options.clip = { x: 0, y: 0, width: VIEWS[view].width, height };
    }

    data = await page.screenshot(options);

    if (data.length <= PICTURE[view].bytes) break;
  }

  return data;
}

// One page in one view, in a browser context of its own: nothing is cached from before.
async function lookAt(browser, spec, view, site, withLinks, context) {
  const size = VIEWS[view];
  const measure = spec.measure === true;
  const throttled = measure && size.mobile;
  const serve = new Map(Object.entries(spec.serve || {}).map(([address, one]) => {
    const url = new URL(address);

    return [url.origin + url.pathname, one];
  }));
  const address = new URL(spec.url);

  if (!sameSite(address, site)) throw new Error('The address is not on this website.');

  if (measure) await context.addInitScript(measureFromStart);
  // A new tab is outside the address checks below, so the browser is started unable to open one
  // (see the launch options). This only spares a page's own script the error.
  await context.addInitScript(() => { window.open = () => null; });

  const hosts = [...new Set([address.origin, site.origin])];
  const cookies = (spec.cookies || []).flatMap((cookie) => hosts.map((url) => ({
    name: cookie.name, value: cookie.value, url,
    // A sign-in cookie: the site's other people's scripts on the page must not read it.
    httpOnly: true, sameSite: 'Lax',
  })));

  if (cookies.length) await context.addCookies(cookies);

  const page = await context.newPage();
  context.on('page', (other) => other.close().catch(() => {}));
  page.on('dialog', (dialog) => dialog.dismiss().catch(() => {}));

  const cdp = await context.newCDPSession(page);
  await cdp.send('Page.enable');
  const mainFrame = (await cdp.send('Page.getFrameTree')).frameTree.frame.id;
  let away = '';

  // Asked over the browser's own protocol, because it stops at every step of a redirect.
  cdp.on('Fetch.requestPaused', (paused) => {
    const id = { requestId: paused.requestId };
    let url = null;

    try {
      url = new URL(paused.request.url);
    } catch (error) { /* Refused below. */ }

    let answer;

    if (!url) {
      answer = cdp.send('Fetch.failRequest', { ...id, errorReason: 'Aborted' });
    } else if (paused.resourceType === 'Document' && paused.frameId === mainFrame && !sameSite(url, site)) {
      away = url.host || url.protocol;
      // "Aborted" leaves the page that is there, instead of putting an error page over it.
      answer = cdp.send('Fetch.failRequest', { ...id, errorReason: 'Aborted' });
    } else if (serve.has(url.origin + url.pathname)) {
      const one = serve.get(url.origin + url.pathname);
      answer = cdp.send('Fetch.fulfillRequest', {
        ...id, responseCode: 200, body: one.base64,
        responseHeaders: [{ name: 'Content-Type', value: one.type }, { name: 'Cache-Control', value: 'no-store' }],
      });
    } else {
      answer = cdp.send('Fetch.continueRequest', id);
    }

    answer.catch(() => {});
  });

  const literal = (text) => text.replace(/[\\*?]/g, '\\$&');
  await cdp.send('Fetch.enable', {
    patterns: [
      { urlPattern: '*', resourceType: 'Document' },
      ...[...serve.keys()].flatMap((key) => [{ urlPattern: literal(key) }, { urlPattern: literal(key) + '\\?*' }]),
    ],
  });

  const records = [];
  const waiting = [];
  const console_ = [];
  const failed = [];

  page.on('console', (message) => {
    if (message.type() === 'error') console_.push(message.text().slice(0, 300));
  });
  page.on('pageerror', (error) => console_.push(String(error.message).slice(0, 300)));
  page.on('response', (response) => {
    if (response.status() >= 400) failed.push({ url: response.url().slice(0, 500), status: response.status() });
  });
  page.on('requestfailed', (request) => {
    if (!/ERR_ABORTED/.test((request.failure() || {}).errorText || '')) failed.push({ url: request.url().slice(0, 500), status: 0 });
  });
  page.on('requestfinished', (request) => waiting.push((async () => {
    const response = await request.response();

    if (!response) return;
    const sizes = await request.sizes();
    const headers = response.headers();
    const timing = request.timing();

    records.push({
      url: request.url(), type: request.resourceType(), bytes: Math.max(0, sizes.responseBodySize) + Math.max(0, sizes.responseHeadersSize),
      body: sizes.responseBodySize, ms: timing.responseEnd > 0 ? Math.round(timing.responseEnd) : null,
      cache: headers['cache-control'] || '', expires: headers.expires || '', encoding: headers['content-encoding'] || '', mime: headers['content-type'] || '',
    });
  })().catch(() => {})));

  if (throttled) {
    // A mid-range phone on slow 4G, as Lighthouse sets it.
    await cdp.send('Network.enable');
    await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 150, downloadThroughput: 1600000 / 8, uploadThroughput: 750000 / 8 });
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
  }

  const gone = () => new Error('It sends visitors to another address: ' + away + '.');
  let status = 0;

  try {
    const response = await page.goto(spec.url, { waitUntil: 'load', timeout: 30000 });
    status = response ? response.status() : 0;
  } catch (error) {
    if (away) throw gone();
    // A page that never finishes loading is still looked at, as far as it got.
    if (!/Timeout/i.test(reason(error)) || !(await page.evaluate(() => Boolean(document.body && document.body.childElementCount)))) throw error;
  }

  await page.waitForLoadState('networkidle', { timeout: 3000 }).catch(() => {});
  await page.evaluate(() => Promise.race([document.fonts.ready.then(() => true), new Promise((done) => setTimeout(done, 3000))]));
  await page.waitForTimeout(300);

  if (away || !sameSite(new URL(page.url()), site)) {
    away = away || new URL(page.url()).host;
    throw gone();
  }

  const load = measure
    ? await page.evaluate(measures)
    : { ttfb: null, fcp: null, lcp: null, lcp_element: null, cls: null, cls_from: [], tbt: null, dom_ready: null, loaded: null };
  load.throttled = throttled ? 'phone on slow 4G' : '';

  if (throttled) {
    await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
  }

  const shot = (full, data) => say({ kind: 'shot', page: spec.id, view, full, data: data.toString('base64') });
  shot(false, await picture(page, view, false));

  // Once down and up again, slowly enough for pictures that wait to be seen.
  await page.evaluate(async (most) => {
    for (let y = 0; y < Math.min(most, document.documentElement.scrollHeight); y += Math.round(window.innerHeight * 0.8)) {
      window.scrollTo({ top: y, behavior: 'instant' });
      await new Promise((done) => setTimeout(done, 100));
    }

    window.scrollTo({ top: 0, behavior: 'instant' });
  }, MAX_HEIGHT);
  await page.waitForFunction(() => [...document.images].every((image) => image.complete || !image.getClientRects().length), null, { timeout: 4000 }).catch(() => {});
  await page.waitForTimeout(300);

  if (spec.full === true) shot(true, await picture(page, view, true));

  const found = await page.evaluate(collect, { view });
  await Promise.race([Promise.allSettled(waiting), new Promise((done) => setTimeout(done, 2000))]);

  const { hrefs, images, blocking, ...facts } = found;
  const unique = [...new Set(hrefs)];
  const inside = unique.filter((href) => sameSite(new URL(href), site)).length;

  say({
    kind: 'facts', page: spec.id, view,
    facts: {
      url: spec.url,
      final_url: page.url().slice(0, 500),
      status,
      ...facts,
      load,
      weight: weigh(records, { images, blocking }, site, size.scale),
      console: [...new Set(console_)].slice(0, 15),
      failed: failed.slice(0, 15),
      links: { internal: inside, external: unique.length - inside, broken: withLinks ? await brokenLinks(context, unique, site) : [] },
    },
  });
}

async function main() {
  const job = await readJob();
  let gone = false;
  left = () => { gone = true; };
  const site = new URL(job.site);

  // sudo clears the environment, so both of these are set here. The browser gets a home of its
  // own that is thrown away, never the home of the user it runs as.
  const home = mkdtempSync(join(tmpdir(), 'wgl-browser-'));
  process.on('exit', () => {
    try {
      rmSync(home, { recursive: true, force: true });
    } catch (error) { /* The system clears its temporary folder. */ }
  });
  process.env.HOME = process.env.USERPROFILE = home;
  process.env.XDG_CONFIG_HOME = join(home, 'config');
  process.env.XDG_CACHE_HOME = join(home, 'cache');

  if (!process.env.PLAYWRIGHT_BROWSERS_PATH && existsSync(join(here, 'browsers'))) process.env.PLAYWRIGHT_BROWSERS_PATH = join(here, 'browsers');

  const { chromium } = await import('playwright-core');
  // Playwright turns Chrome's pop-up blocker off, so a link or a form with a target would open a
  // tab that no address check watches.
  const options = { headless: true, handleSIGINT: false, handleSIGTERM: false, handleSIGHUP: false, args: ['--block-new-web-contents'] };

  // What a proxy cannot carry, a call straight to an address over UDP, is turned off.
  options.proxy = { server: 'http://127.0.0.1:' + await startGate(site), bypass: '<-loopback>' };
  options.args.push('--disable-quic', '--force-webrtc-ip-handling-policy=disable_non_proxied_udp', '--webrtc-ip-handling-policy=disable_non_proxied_udp');

  let browser;

  // Pages carry other people's scripts, and this user can write the website: without Chrome's own
  // sandbox a fault in Chrome would reach it. It starts without one only when the owner said so.
  const sandbox = job.sandbox !== false;

  try {
    browser = await chromium.launch({ ...options, chromiumSandbox: sandbox });
  } catch (error) {
    if (!/sandbox|failed to move to new namespace/i.test(reason(error))) throw error;

    throw new Error('Chrome was not started: this system does not allow its sandbox to this user.');
  }

  const stop = async (why) => {
    if (why) say({ kind: 'error', error: why });
    setTimeout(() => process.exit(0), 2000).unref();
    await browser.close().catch(() => {});
    process.stdout.write('', () => process.exit(0));
  };
  process.on('SIGTERM', () => stop('The browser was stopped.'));
  process.on('SIGINT', () => stop('The browser was stopped.'));
  left = () => stop('');

  if (gone) {
    await stop('');

    return;
  }

  const watchdog = setTimeout(() => stop('The browser ran out of time.'), Math.max(1, Number(job.seconds) || 145) * 1000);

  say({ kind: 'browser', version: browser.version(), sandbox });

  // Headless stays in the name, so that analytics can leave these visits out. "Mobile" is what
  // most servers look for before sending their phone pages.
  const phoneAgent = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/'
    + browser.version().split('.')[0] + '.0.0.0 Mobile Safari/537.36';

  try {
    for (const spec of job.pages) {
      for (const view of spec.views) {
        say({ kind: 'open', page: spec.id, view });
        const size = VIEWS[view];
        const context = await browser.newContext({
          viewport: { width: size.width, height: size.height },
          deviceScaleFactor: size.scale,
          isMobile: size.mobile,
          hasTouch: size.mobile,
          ...(size.mobile ? { userAgent: phoneAgent } : {}),
          acceptDownloads: false,
          serviceWorkers: 'block',
          permissions: [],
        });
        let timer;

        try {
          // The links are the same in both views, so they are asked for once.
          const withLinks = spec.measure === true && (view === 'desktop' || !spec.views.includes('desktop'));
          await Promise.race([
            lookAt(browser, spec, view, site, withLinks, context),
            new Promise((unused, fail) => {
              timer = setTimeout(() => fail(new Error('The page took longer than ' + PAGE_MS / 1000 + ' seconds.')), PAGE_MS);
            }),
          ]);
          say({ kind: 'page', page: spec.id, view, ok: true, error: '' });
        } catch (error) {
          say({ kind: 'page', page: spec.id, view, ok: false, error: reason(error).split('\n')[0].slice(0, 300) });
        } finally {
          clearTimeout(timer);
          await context.close().catch(() => {});
        }
      }
    }
  } finally {
    clearTimeout(watchdog);
    left = () => {};
    await browser.close().catch(() => {});
  }
}

main().catch((error) => {
  say({ kind: 'error', error: reason(error) });
  process.exitCode = 1;
}).finally(() => {
  // Left open, it would keep this running.
  process.stdin.destroy();
});
