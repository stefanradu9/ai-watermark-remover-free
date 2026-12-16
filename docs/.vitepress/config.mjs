import { defineConfig } from 'vitepress'

const repo = 'https://github.com/stefanradu9/ai-watermark-remover-free'
export default defineConfig({
  title: 'WTA – AI Watermark Remover',
  description: 'Scan WordPress text and images, review the results and restore earlier changes.',
  base: '/ai-watermark-remover-free/',
  themeConfig: {
    siteTitle: 'WTA · Free 1.0',
    logo: '/wta.svg',
    search: { provider: 'local' },
    nav: [
      { text: 'Download ZIP', link: repo + '/releases/latest/download/wta-ai-watermark-remover.zip' },
      { text: 'GitHub', link: repo }
    ],
    sidebar: [
      { text: 'Getting started', items: [
        { text: 'Your first scan', link: '/' },
        { text: 'Install or upgrade', link: '/install' }
      ] },
      { text: 'Review content', items: [
        { text: 'Posts and Elementor', link: '/text' },
        { text: 'Image metadata', link: '/images' },
        { text: 'Batch scanning', link: '/batch' }
      ] },
      { text: 'Recovery and help', items: [
        { text: 'Undo and backups', link: '/restore' },
        { text: 'Troubleshooting', link: '/help' }
      ] }
    ],
    editLink: { pattern: repo + '/edit/main/docs/:path', text: 'Edit this page on GitHub' }
  }
})
