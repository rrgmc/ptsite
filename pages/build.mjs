// Builds the GitHub Pages site into pages/dist: the landing page (index.html here) and every Markdown file of
// docs/ as a page. Fails on a link to a file or a heading that does not exist.
import { cpSync, existsSync, mkdirSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { dirname, join, posix } from 'node:path';
import { fileURLToPath } from 'node:url';
import GithubSlugger from 'github-slugger';
import { Marked } from 'marked';

const REPO = 'https://github.com/rrgmc/ptsite';
const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, '..');
const dist = join(here, 'dist');

const read = (path) => readFileSync(join(root, path), 'utf8').replaceAll('\r\n', '\n');
const write = (path, text) => {
  mkdirSync(dirname(join(dist, path)), { recursive: true });
  writeFileSync(join(dist, path), text);
};

/** The Markdown files of a folder, its README first. */
const list = (folder) =>
  readdirSync(join(root, folder))
    .filter((name) => name.endsWith('.md'))
    .sort((a, b) => (b === 'README.md') - (a === 'README.md') || a.localeCompare(b))
    .map((name) => `${folder}/${name}`);

// The menu of the docs, in this order.
const GROUPS = [
  { title: 'Guides', files: ['docs/new-site.md'] },
  { title: 'Specs: the rules', files: list('docs/specs') },
  { title: 'Architecture', files: list('docs/architecture') },
  { title: 'Decisions', files: list('docs/decisions') },
];
const files = GROUPS.flatMap((group) => group.files);

const errors = readdirSync(join(root, 'docs'), { recursive: true })
  .map((name) => `docs/${name.replaceAll('\\', '/')}`)
  .filter((name) => name.endsWith('.md') && !files.includes(name))
  .map((name) => `${name}: not in the menu, add it to GROUPS in pages/build.mjs`);

function stopOnErrors() {
  if (errors.length === 0) return;
  console.error(errors.join('\n'));
  process.exit(1);
}

const outputOf = (file) => file.replace(/README\.md$/, 'index.html').replace(/\.md$/, '.html');
/** The address of a built page or file, seen from the page of a doc. */
const relative = (file, target) => posix.relative(posix.dirname(file), target);

const anchors = [];

/** Where a link of a doc leads on the site: another page, or GitHub for a file that has no page. */
function resolveLink(file, href) {
  if (/^[a-z]+:/i.test(href)) return href;
  const [path, hash] = href.split('#');
  const target = path === '' ? file : posix.join(posix.dirname(file), decodeURI(path)).replace(/\/$/, '');
  if (!existsSync(join(root, target))) {
    errors.push(`${file}: no such file: ${href}`);
    return href;
  }
  const suffix = hash ? `#${hash}` : '';
  if (files.includes(target)) {
    if (hash) anchors.push({ file, href, target, hash });
    return path === '' ? suffix : relative(file, outputOf(target)) + suffix;
  }
  const kind = statSync(join(root, target)).isDirectory() ? 'tree' : 'blob';
  return `${REPO}/${kind}/master/${target}${suffix}`;
}

const ENTITIES = { '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&#39;': "'" };
const decode = (text) => text.replace(/&(?:amp|lt|gt|quot|#39);/g, (entity) => ENTITIES[entity]);

/**
 * The specs number some rules "5a.". Markdown has no such list item and runs it into rule 5. This makes it a
 * paragraph of its own inside rule 5.
 */
const splitSubRules = (markdown) =>
  markdown.replace(/^(\d+)[a-z]\. /gm, (start, number) => `\n${' '.repeat(number.length + 2)}${start}`);

function renderMarkdown(file) {
  const slugger = new GithubSlugger();
  const ids = new Set();
  let title = file;
  const marked = new Marked({
    walkTokens(token) {
      if (token.type === 'link') token.href = resolveLink(file, token.href);
    },
    renderer: {
      heading({ tokens, depth }) {
        const html = this.parser.parseInline(tokens).replace(/<\/?a\b[^>]*>/g, '');
        const text = html.replace(/<[^>]+>/g, '');
        // The same ids as on GitHub, so a link to a heading works in both places.
        const id = slugger.slug(decode(text));
        ids.add(id);
        if (depth === 1) title = text;
        return `<h${depth} id="${id}"><a class="anchor" href="#${id}">${html}</a></h${depth}>\n`;
      },
    },
  });
  const html = marked
    .parse(splitSubRules(read(file)))
    .replaceAll('<table>', '<div class="scroll" tabindex="0" role="region" aria-label="Table"><table>')
    .replaceAll('</table>', '</table></div>');
  return { title, html, ids };
}

const pages = new Map(files.map((file) => [file, renderMarkdown(file)]));
for (const { file, href, target, hash } of anchors) {
  if (!pages.get(target).ids.has(hash)) errors.push(`${file}: no such heading: ${href}`);
}
stopOnErrors();

const label = (file) =>
  file.endsWith('README.md') ? 'Overview' : pages.get(file).title.replace(/ \(&quot;.*\)$/, '');

const menu = (current) =>
  GROUPS.map((group) => {
    const items = group.files.map((file) => {
      const here = file === current ? ' aria-current="page"' : '';
      return `<li><a href="${relative(current, outputOf(file))}"${here}>${label(file)}</a></li>`;
    });
    return `<h2>${group.title}</h2><ul>${items.join('')}</ul>`;
  }).join('');

const template = read('pages/doc.html');
const page = (file, title, html, source) => {
  const values = { title, html, menu: menu(file), base: relative(file, '.'), source: `${REPO}/${source}` };
  return template.replace(/\{\{(\w+)\}\}/g, (_, key) => values[key]);
};

rmSync(dist, { recursive: true, force: true });
for (const [file, { title, html }] of pages) {
  write(outputOf(file), page(file, title, html, `blob/master/${file}`));
}
write('docs/index.html', page('docs/README.md', 'Documentation', read('pages/docs-index.html'), 'tree/master/docs'));
write('index.html', read('pages/index.html'));
write('404.html', read('pages/404.html'));
// The design tokens of the app, so the site keeps its colors: Tailwind's @theme block becomes plain CSS.
const tokens = read('frontend/src/tokens/tokens.css')
  .replace('@theme', ':root')
  .replace(/^\s*--color-\*:.*\n/m, '');
write('style.css', `${tokens}\n${read('pages/style.css')}`);
cpSync(join(here, 'icon.svg'), join(dist, 'icon.svg'));
cpSync(join(root, 'docs/screens'), join(dist, 'screens'), { recursive: true });

for (const source of ['index.html', 'docs/index.html']) {
  const html = readFileSync(join(dist, source), 'utf8');
  for (const [, path] of html.matchAll(/(?:href|src)="(?!https?:|#|data:)([^"#]+)/g)) {
    if (!existsSync(join(dist, dirname(source), path))) errors.push(`${source}: no such page: ${path}`);
  }
}
stopOnErrors();
console.log(`Built ${pages.size + 2} pages into pages/dist`);
