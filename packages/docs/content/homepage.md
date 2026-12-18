---
title: 'Pushword - The Modern CMS for Developers (ready for AI era)'
h1: 'Finally, a CMS that gets out of your way'
searchExcerpt: 'Pushword is an open-source PHP CMS for content sites. Edit in the browser, sync Markdown with Git and publish a dynamic or static site.'
publishedAt: '2025-12-21 21:55'
name: Pushword
software:
  codeRepository: 'https://github.com/Pushword/Pushword'
  license: 'https://spdx.org/licenses/MIT.html'
  author:
    '@type': Person
    '@id': 'https://piedweb.fr/#robin-delattre'
    name: Robin Delattre
    affiliation:
      '@type': Organization
      '@id': 'https://piedweb.fr/#business'
      name: Pied Web
      url: 'https://piedweb.fr/'
template: /page/homepage.html.twig
prose: ''
twig: 1
raw: 1
---

<div class="max-w-3xl mx-auto px-6">

<section class="pt-20 pb-16">
  <p class="text-sm font-medium tracking-widest uppercase text-[oklch(45%_0.13_35)] mb-6">An open-source CMS</p>
  <h1 class="text-4xl md:text-5xl lg:text-6xl font-semibold tracking-tight leading-[1.05] mb-6 text-stone-900 dark:text-stone-100">
    Finally, a CMS that gets out of your way.
  </h1>
  <p class="text-xl leading-relaxed text-stone-600 dark:text-stone-300 max-w-2xl mb-10">
    Modern PHP, with <span class="text-stone-900 dark:text-stone-100 font-medium">optional Rust acceleration.</span> Many sites and languages from one install. Ready for the AI era.
  </p>
  <div class="flex flex-wrap gap-3 items-center">
    <a href="/installation" class="inline-flex items-center px-5 py-2.5 bg-stone-900 text-stone-50 text-sm font-medium rounded-md hover:bg-stone-700 dark:bg-stone-100 dark:text-stone-900 dark:hover:bg-stone-300">
      Get started
    </a>
    <a href="{{ page.software.codeRepository }}" class="inline-flex items-center gap-2 px-5 py-2.5 text-sm font-medium text-stone-900 border border-stone-300 rounded-md hover:border-stone-500 dark:text-stone-100 dark:border-stone-700 dark:hover:border-stone-500">
      {{ svg('github', {'class': 'w-4 h-4'}) }}
      Star on GitHub
    </a>
    <span class="ml-1 text-sm text-stone-500 dark:text-stone-500">MIT, free forever</span>
  </div>
</section>

</div>

<div class="max-w-5xl mx-auto px-6 mb-16">
  <figure class="rounded-lg border border-stone-200 dark:border-stone-800 overflow-hidden bg-white dark:bg-stone-900">
    <img src="/media/admin-blockeditor.png" alt="Pushword block editor" class="w-full">
  </figure>
  <figcaption class="mt-4 text-center text-sm text-stone-500 dark:text-stone-500">Build marketing sites and content-driven apps. See how we publish <a class="underline underline-offset-4" href="/blog/documentation-cms">this documentation</a> with Pushword.</figcaption>
</div>

<div class="max-w-5xl mx-auto px-6 mb-4">
  <section class="grid md:grid-cols-2 gap-8 md:gap-12 rounded-lg bg-stone-900 px-6 py-10 md:px-12 md:py-12 text-stone-100">
    <div>
      <p class="text-sm font-medium tracking-widest uppercase text-[oklch(70%_0.13_35)] mb-3">Optional native acceleration</p>
      <h2 class="text-3xl md:text-4xl font-semibold tracking-tight mb-4">Rust for the expensive work.</h2>
      <p class="text-stone-300 leading-relaxed mb-6">PHP runs the CMS. Opt-in Rust workers handle selected heavy work, while PHP remains the default and fallback.</p>
      <a href="/native-acceleration" class="inline-flex items-center gap-2 text-sm font-medium text-stone-100 underline underline-offset-4 hover:text-[oklch(80%_0.13_35)]">Explore Rust acceleration <span aria-hidden="true">→</span></a>
    </div>
    <div class="flex flex-col justify-center">
      <p class="text-sm text-stone-400 mb-4">Experimental integrations for</p>
      <ul class="space-y-3 text-stone-100">
        <li class="border-t border-stone-700 pt-3">Content analysis</li>
        <li class="border-t border-stone-700 pt-3">Eligible Markdown conversion</li>
        <li class="border-t border-stone-700 pt-3">Static HTML minification</li>
      </ul>
    </div>
  </section>
</div>

<div class="max-w-3xl mx-auto px-6">

<section class="py-20 border-t border-stone-200 dark:border-stone-800">
  <p class="text-sm font-medium tracking-widest uppercase text-[oklch(45%_0.13_35)] mb-3">What you get</p>
  <h2 class="text-3xl md:text-4xl font-semibold tracking-tight mb-10 text-stone-900 dark:text-stone-100">Six things Pushword does well.</h2>

  <dl class="grid sm:grid-cols-2 gap-x-10 gap-y-10">

    <div class="flex gap-5">
      <span class="font-mono text-2xl font-light tabular-nums text-[oklch(45%_0.13_35)] leading-none pt-1">01</span>
      <div>
        <dt class="text-lg font-semibold mb-2 text-stone-900 dark:text-stone-100">AI-native editing</dt>
        <dd class="text-stone-600 dark:text-stone-300">Flat-file mode lets Cursor, Claude, and Copilot edit your Markdown directly — and a REST API takes it further, letting agents drive a live site.</dd>
      </div>
    </div>

    <div class="flex gap-5">
      <span class="font-mono text-2xl font-light tabular-nums text-[oklch(45%_0.13_35)] leading-none pt-1">02</span>
      <div>
        <dt class="text-lg font-semibold mb-2 text-stone-900 dark:text-stone-100">Symfony and PHP</dt>
        <dd class="text-stone-600 dark:text-stone-300">PHP 8.5, Symfony 8, Doctrine 3, Tailwind 4. See both ways to <a class="underline underline-offset-4" href="/blog/symfony-cms">set up the Symfony CMS</a>.</dd>
      </div>
    </div>

    <div class="flex gap-5">
      <span class="font-mono text-2xl font-light tabular-nums text-[oklch(45%_0.13_35)] leading-none pt-1">03</span>
      <div>
        <dt class="text-lg font-semibold mb-2 text-stone-900 dark:text-stone-100">Designed for SEO / GEO</dt>
        <dd class="text-stone-600 dark:text-stone-300">Set page metadata and keep old URLs working when you move a page. <a class="underline underline-offset-4" href="/blog/seo-cms">Follow a tested SEO migration</a>.</dd>
      </div>
    </div>

    <div class="flex gap-5">
      <span class="font-mono text-2xl font-light tabular-nums text-[oklch(45%_0.13_35)] leading-none pt-1">04</span>
      <div>
        <dt class="text-lg font-semibold mb-2 text-stone-900 dark:text-stone-100">Multi-site and i18n native</dt>
        <dd class="text-stone-600 dark:text-stone-300">No WPML. No plugins. Multiple sites and languages live in the core.</dd>
      </div>
    </div>

    <div class="flex gap-5">
      <span class="font-mono text-2xl font-light tabular-nums text-[oklch(45%_0.13_35)] leading-none pt-1">05</span>
      <div>
        <dt class="text-lg font-semibold mb-2 text-stone-900 dark:text-stone-100">Deploy anywhere</dt>
        <dd class="text-stone-600 dark:text-stone-300">Static generation is built in. GitHub Pages, Netlify, Vercel, or any PHP host.</dd>
      </div>
    </div>

    <div class="flex gap-5">
      <span class="font-mono text-2xl font-light tabular-nums text-[oklch(45%_0.13_35)] leading-none pt-1">06</span>
      <div>
        <dt class="text-lg font-semibold mb-2 text-stone-900 dark:text-stone-100">Page versioning</dt>
        <dd class="text-stone-600 dark:text-stone-300">Track changes, compare versions side by side, restore with confidence. Full history.</dd>
      </div>
    </div>

  </dl>
</section>

</div>

<section class="py-20 border-t border-stone-200 dark:border-stone-800">
  <div class="max-w-5xl mx-auto px-6">
    <p class="text-sm font-medium tracking-widest uppercase text-[oklch(45%_0.13_35)] mb-3">Two workflows</p>
    <h2 class="text-3xl md:text-4xl font-semibold tracking-tight mb-10 text-stone-900 dark:text-stone-100">Pick the one that fits your team.</h2>

    <div class="grid md:grid-cols-2 gap-10">
      <div>
        <h3 class="text-xs font-semibold tracking-widest uppercase text-stone-500 mb-2">For developers</h3>
        <p class="text-lg font-semibold mb-3 text-stone-900 dark:text-stone-100"><a class="underline underline-offset-4" href="/blog/markdown-cms">Flat-file CMS workflow</a></p>
        <ul class="text-stone-600 dark:text-stone-300 space-y-1.5 mb-5 text-[15px]">
          <li>Git-native version control</li>
          <li>AI tools work directly on files</li>
          <li>Use VSCode, Cursor, Vim, Obsidian</li>
          <li>Markdown with YAML frontmatter</li>
        </ul>
        <pre class="font-mono text-xs leading-relaxed bg-stone-900 text-stone-300 rounded-md p-4 overflow-x-auto"><span class="text-stone-500">---</span>

<span class="text-[oklch(70%_0.13_35)]">title:</span> <span class="text-stone-100">'My Article'</span>
<span class="text-[oklch(70%_0.13_35)]">publishedAt:</span> <span class="text-stone-100">'2025-01-15'</span>
<span class="text-stone-500">---</span>
Your content here...</pre>

</div>
<div>
<h3 class="text-xs font-semibold tracking-widest uppercase text-stone-500 mb-2">For content editors</h3>
<p class="text-lg font-semibold mb-3 text-stone-900 dark:text-stone-100">Admin dashboard</p>
<ul class="text-stone-600 dark:text-stone-300 space-y-1.5 mb-5 text-[15px]">
<li>Notion-style block editor</li>
<li>Drag and drop media (auto WebP)</li>
<li><a class="underline underline-offset-4" href="/blog/multilingual-multisite-cms#see-which-translations-need-a-review">Translation review across sites</a></li>
</ul>
<p class="text-stone-600 dark:text-stone-300 mb-5 text-[15px]">Check your edits in the mobile and desktop preview as you write. With the Version extension, send a saved revision to a colleague so they can see what changed and request corrections.</p>
<img src="/media/admin-pagelist.png" alt="Pushword admin page list" class="w-full rounded-md border border-stone-200 dark:border-stone-800">
</div>
</div>

  </div>
</section>

<section class="py-20 border-t border-stone-200 dark:border-stone-800">
  <div class="max-w-5xl mx-auto px-6">
    <p class="text-sm font-medium tracking-widest uppercase text-[oklch(45%_0.13_35)] mb-3">Beyond flat-file</p>
    <h2 class="text-3xl md:text-4xl font-semibold tracking-tight mb-4 text-stone-900 dark:text-stone-100">Flat files were only the start.</h2>
    <p class="text-lg text-stone-600 dark:text-stone-300 leading-relaxed max-w-2xl mb-12">
      Flat files let an AI edit Markdown on your laptop. But your content lives on a live, multi-site instance — so we built a REST API that mirrors the whole admin (pages, media, redirections, even dead-link scans) and is designed, field by field, for agents to drive. Point Claude Code at it and editors run advanced content operations in plain language, straight to production — safely.
    </p>

    <dl class="grid sm:grid-cols-2 gap-x-10 gap-y-10 mb-14">
      <div>
        <dt class="text-lg font-semibold mb-2 text-stone-900 dark:text-stone-100">Self-describing</dt>
        <dd class="text-stone-600 dark:text-stone-300 text-[15px]"><code class="font-mono text-[oklch(45%_0.13_35)] dark:text-[oklch(70%_0.13_35)]">GET /api/docs</code> returns a live OpenAPI 3.1 spec built from the controllers themselves. An agent discovers every route and field before it authenticates — no docs to ship, never out of date.</dd>
      </div>
      <div>
        <dt class="text-lg font-semibold mb-2 text-stone-900 dark:text-stone-100">Token-efficient edits</dt>
        <dd class="text-stone-600 dark:text-stone-300 text-[15px]"><code class="font-mono text-[oklch(45%_0.13_35)] dark:text-[oklch(70%_0.13_35)]">PATCH</code> takes anchored find/replace, so an agent sends only the slice it changed — not the whole page. Each anchor must match exactly once, or the write is refused: a loud error beats a silent wrong edit.</dd>
      </div>
      <div>
        <dt class="text-lg font-semibold mb-2 text-stone-900 dark:text-stone-100">Safe concurrency</dt>
        <dd class="text-stone-600 dark:text-stone-300 text-[15px]">Every page carries a revision; writes send <code class="font-mono text-[oklch(45%_0.13_35)] dark:text-[oklch(70%_0.13_35)]">If-Match</code>. An agent and a human can't clobber each other — a stale write returns <code class="font-mono text-[oklch(45%_0.13_35)] dark:text-[oklch(70%_0.13_35)]">409</code> with the fresh page to rebase on.</dd>
      </div>
      <div>
        <dt class="text-lg font-semibold mb-2 text-stone-900 dark:text-stone-100">Publish when ready</dt>
        <dd class="text-stone-600 dark:text-stone-300 text-[15px]">New pages can start as drafts, and a publication hold keeps a cached page live while edits stage behind it. <code class="font-mono text-[oklch(45%_0.13_35)] dark:text-[oklch(70%_0.13_35)]">ROLE_EDITOR</code> gates every token, and the Version extension diffs each revision.</dd>
      </div>
    </dl>

    <div class="grid md:grid-cols-2 gap-10">
      <div>
        <h3 class="text-xs font-semibold tracking-widest uppercase text-stone-500 mb-3">One anchored edit — not the whole page</h3>
        <pre class="font-mono text-xs leading-relaxed bg-stone-900 text-stone-300 rounded-md p-4 overflow-x-auto"><span class="text-[oklch(70%_0.13_35)]">PATCH</span> /api/page/example.com/pricing

<span class="text-[oklch(70%_0.13_35)]">If-Match:</span> <span class="text-stone-100">66a3f1b2…</span>

{ <span class="text-[oklch(70%_0.13_35)]">"edits"</span>: [
{ <span class="text-[oklch(70%_0.13_35)]">"find"</span>: <span class="text-stone-100">"From 90€"</span>, <span class="text-[oklch(70%_0.13_35)]">"replace"</span>: <span class="text-stone-100">"From 120€"</span> }
] }</pre>
</div>
<div>
<h3 class="text-xs font-semibold tracking-widest uppercase text-stone-500 mb-3">In production today</h3>
<p class="text-stone-600 dark:text-stone-300 text-[15px] mb-6">
Real brand sites are edited entirely through this API. Marketing teams open Claude Code, type what they want in plain French or English, and every save syncs to production with optimistic locking. Work that needs review waits as a draft or behind a publication hold until someone publishes it.
</p>
<div class="flex flex-wrap gap-3 items-center">
<a href="/ai-agents" class="inline-flex items-center px-5 py-2.5 bg-stone-900 text-stone-50 text-sm font-medium rounded-md hover:bg-stone-700 dark:bg-stone-100 dark:text-stone-900 dark:hover:bg-stone-300">
Pushword for AI agents
</a>
<a href="/extension/api" class="inline-flex items-center px-5 py-2.5 text-sm font-medium text-stone-900 border border-stone-300 rounded-md hover:border-stone-500 dark:text-stone-100 dark:border-stone-700 dark:hover:border-stone-500">
API reference
</a>
</div>
</div>
</div>
  </div>
</section>

<div class="max-w-3xl mx-auto px-6">

<section class="py-20 border-t border-stone-200 dark:border-stone-800">
  <div class="bg-stone-100 dark:bg-stone-900 border border-stone-200 dark:border-stone-800 rounded-lg p-10">
    <p class="text-sm font-medium tracking-widest uppercase text-[oklch(45%_0.13_35)] mb-3">Compare</p>
    <h2 class="text-3xl md:text-4xl font-semibold tracking-tight mb-4 text-stone-900 dark:text-stone-100">How does Pushword stack up?</h2>
    <p class="text-stone-600 dark:text-stone-300 mb-6 text-lg max-w-2xl">Against WordPress, Statamic, and Sulu, across features, performance, and DX.</p>
    <a href="/blog/cms-comparison" class="inline-flex items-center px-5 py-2.5 bg-stone-900 text-stone-50 text-sm font-medium rounded-md hover:bg-stone-700 dark:bg-stone-100 dark:text-stone-900 dark:hover:bg-stone-300">
      Read the comparison
    </a>
  </div>
</section>

</div>

<section class="py-20 border-t border-stone-200 dark:border-stone-800">
  <div class="max-w-(--breakpoint-xl) mx-auto px-6">
    <p class="text-sm font-medium tracking-widest uppercase text-[oklch(45%_0.13_35)] mb-3">Built with Pushword</p>
    <h2 class="text-3xl md:text-4xl font-semibold tracking-tight mb-10 text-stone-900 dark:text-stone-100">Real sites, real performance.</h2>

    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
      <a href="https://us.altimood.com" class="block group">
        <div class="rounded-md border border-stone-200 dark:border-stone-800 overflow-hidden group-hover:border-stone-400 dark:group-hover:border-stone-600">
          <img src="/media/altimood.png" alt="altimood.com" class="w-full">
        </div>
        <span class="block mt-2 text-sm text-stone-600 dark:text-stone-400 group-hover:text-stone-900 dark:group-hover:text-stone-100">altimood.com</span>
      </a>
      <a href="https://us.kelifos.travel" class="block group">
        <div class="rounded-md border border-stone-200 dark:border-stone-800 overflow-hidden group-hover:border-stone-400 dark:group-hover:border-stone-600">
          <img src="/media/kelifos.png" alt="kelifos.travel" class="w-full">
        </div>
        <span class="block mt-2 text-sm text-stone-600 dark:text-stone-400 group-hover:text-stone-900 dark:group-hover:text-stone-100">kelifos.travel</span>
      </a>
      <a href="https://piedweb.com" class="block group">
        <div class="rounded-md border border-stone-200 dark:border-stone-800 overflow-hidden group-hover:border-stone-400 dark:group-hover:border-stone-600">
          <img src="/media/piedweb.png" alt="piedweb.com" class="w-full">
        </div>
        <span class="block mt-2 text-sm text-stone-600 dark:text-stone-400 group-hover:text-stone-900 dark:group-hover:text-stone-100">piedweb.com</span>
      </a>
      <a href="https://en.piedvert.com" class="block group">
        <div class="rounded-md border border-stone-200 dark:border-stone-800 overflow-hidden group-hover:border-stone-400 dark:group-hover:border-stone-600">
          <img src="/media/piedvert.png" alt="piedvert.com" class="w-full">
        </div>
        <span class="block mt-2 text-sm text-stone-600 dark:text-stone-400 group-hover:text-stone-900 dark:group-hover:text-stone-100">piedvert.com</span>
      </a>
    </div>

  </div>
</section>

<div class="max-w-3xl mx-auto px-6">

<section class="py-20 border-t border-stone-200 dark:border-stone-800">
  <p class="text-sm font-medium tracking-widest uppercase text-[oklch(45%_0.13_35)] mb-3">Pricing</p>
  <h2 class="text-3xl md:text-4xl font-semibold tracking-tight mb-6 text-stone-900 dark:text-stone-100">Free. Forever. MIT-licensed.</h2>
  <p class="text-lg text-stone-600 dark:text-stone-300 leading-relaxed mb-3">
    All features, unlimited sites, no user caps, commercial use allowed. If Pushword helps you ship, star the repo or share it. If you need custom development, <a href="https://piedweb.com" class="text-[oklch(45%_0.13_35)] hover:underline">PiedWeb</a> offers paid support.
  </p>
</section>

<section class="py-24 border-t border-stone-200 dark:border-stone-800">
  <h2 class="text-3xl md:text-4xl font-semibold tracking-tight mb-8 text-stone-900 dark:text-stone-100">Ready to build something good?</h2>
  <pre class="font-mono text-sm bg-stone-900 text-stone-100 rounded-md p-5 mb-6 overflow-x-auto">composer create-project pushword/new my-project "^1.0"</pre>
  <div class="flex flex-wrap gap-3">
    <a href="/installation" class="inline-flex items-center px-5 py-2.5 bg-stone-900 text-stone-50 text-sm font-medium rounded-md hover:bg-stone-700 dark:bg-stone-100 dark:text-stone-900 dark:hover:bg-stone-300">
      Start building
    </a>
    <a href="/architecture" class="inline-flex items-center px-5 py-2.5 text-sm font-medium text-stone-900 border border-stone-300 rounded-md hover:border-stone-500 dark:text-stone-100 dark:border-stone-700 dark:hover:border-stone-500">
      Read the docs
    </a>
  </div>
</section>

</div>
