import { defineConfig } from 'vitepress'
import { writeFile } from 'node:fs/promises'
import { join } from 'node:path'

const repo = 'https://github.com/stefanradu9/ai-watermark-remover-free'
const site = 'https://aiwatermarkremoverplugin.com'
const base = '/documentation/'
const groups = [
  ['Start here', [
    ['index', '', 'Documentation', 'Choose a guide for the WordPress plugin or online checker and learn how to run your first scan.'],
    ['install', 'installation/', 'Install or upgrade', 'Install WTA Free or move from the original GitHub plugin while keeping existing recovery data.'],
    ['start', 'getting-started/', 'Your first scan', 'Scan a WordPress draft and interpret the results without changing your content.']
  ]],
  ['WordPress plugin', [
    ['plugin', 'wordpress-plugin/', 'Plugin overview', 'Find the right controls in the Tools dashboard, the WordPress editor and the Media Library.'],
    ['text', 'wordpress-plugin/scan-text/', 'Posts and Elementor', 'Review invisible Unicode in WordPress posts, pages and Elementor text before cleaning.'],
    ['images', 'wordpress-plugin/clean-images/', 'Image metadata', 'Choose which metadata to remove from JPEG, PNG and WebP files while preserving pixels.'],
    ['batch', 'wordpress-plugin/batch-scanning/', 'Batch scanning', 'Check your media library or posts and pages, pause a scan and review individual results.'],
    ['restore', 'wordpress-plugin/backup-restore/', 'Undo and backups', 'Restore a previous clean using WordPress revisions or encrypted image backups.']
  ]],
  ['Other products', [
    ['web', 'web-app/', 'Online checker', 'Try a sample and inspect text or an image in the web tool without installing WordPress.'],
    ['pro', 'pro/', 'WordPress PRO', 'Compare the Free WordPress plugin, the planned PRO add-on and the web service.']
  ]],
  ['Help', [
    ['help', 'troubleshooting/', 'Troubleshooting', 'Resolve missing controls, partial image scans and missing rollback operations.'],
    ['faq', 'faq/', 'Frequently asked questions', 'Understand what a detection means, how scans handle your data and which watermarks stay visible.'],
    ['changes', 'changelog/', 'Changelog', 'Review changes in WTA Free 1.0.0 and find migration instructions for earlier versions.']
  ]]
]
const pages = groups.flatMap(([, items]) => items)
const paths = Object.fromEntries(pages.map(([id, path]) => [id + '.md', path]))
const rewrites = Object.fromEntries(pages.slice(1).map(([id,path]) => [id + '.md', path + 'index.md']))
const home = site + base

export default defineConfig({
  title: 'AI Watermark Remover',
  description: pages[0][3],
  base, rewrites, cleanUrls: true,
  head: [['link', { rel: 'icon', href: base + 'wta.svg' }]],
  markdown: {
    config(md) {
      // Keep relative Markdown links usable both in the GitHub source and on the site.
      md.core.ruler.before('normalize', 'docs-routes', state => {
        state.src = state.src.replace(/\]\(([\w-]+\.md)(#[^)]*)?\)/g, (all, file, hash) =>
          file in paths ? '](/' + paths[file] + (hash || '') + ')' : all)
      })
    }
  },
  transformPageData(data) {
    const page = pages.find(([id, path]) => data.relativePath === path + 'index.md' || data.relativePath === id + '.md')
    if (!page) return
    const [,path,label,description] = page
    const url = home + path
    const items = [{ '@type':'ListItem', position:1, name:'Home', item:site+'/' },
      { '@type':'ListItem', position:2, name:'Documentation', item:home }]
    if (path) items.push({ '@type':'ListItem', position:3, name:label, item:url })
    data.description = description
    data.frontmatter.description = description
    data.frontmatter.head = [
      ['link', { rel:'canonical', href:url }],
      ['meta', { property:'og:url', content:url }],
      ['meta', { property:'og:title', content:label + ' | AI Watermark Remover' }],
      ['meta', { property:'og:description', content:description }],
      ['script', { type:'application/ld+json' }, JSON.stringify({
        '@context':'https://schema.org', '@graph':[
          { '@type':'BreadcrumbList', itemListElement:items },
          { '@type':path ? 'TechArticle' : 'CollectionPage', headline:data.title, description, url, inLanguage:'en' }
        ]
      })]
    ]
  },
  async buildEnd({outDir}) {
    const urls = pages.map(([,path]) => '<url><loc>' + home + path + '</loc></url>')
    await writeFile(join(outDir, 'sitemap.xml'), '<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n' + urls.join('\n') + '\n</urlset>\n')
  },
  themeConfig: {
    siteTitle: 'AI Watermark Remover',
    logo: '/wta.svg',
    search: { provider: 'local' },
    nav: [
      { text:'WordPress plugin', link:site+'/wordpress-plugin/', target:'_self' },
      { text:'Free checker', link:site+'/ai-watermark-checker/', target:'_self' },
      { text:'Pricing', link:site+'/pricing/', target:'_self' },
      { text:'Download Free', link:repo+'/releases/latest/download/wta-ai-watermark-remover.zip' }
    ],
    sidebar: groups.map(([text,items]) => ({ text, items:items.map(([,path,label]) => ({text:label,link:'/'+path})) })),
    editLink: { pattern: repo + '/edit/main/docs/:path', text: 'Edit on GitHub' }
  }
})
