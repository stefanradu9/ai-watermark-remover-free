import DefaultTheme from 'vitepress/theme'
import { h } from 'vue'
import { useData, withBase } from 'vitepress'
import './style.css'

const home = 'https://aiwatermarkremoverplugin.com/'
const link = (href, label) => h('a', { href }, label)
export default {
  extends: DefaultTheme,
  Layout() {
    const { page } = useData()
    return h(DefaultTheme.Layout, null, {
      'doc-before': () => h('nav', { class:'trail', 'aria-label':'Breadcrumb' }, [
        link(home, 'Home'), ' / ', link(withBase('/'), 'Documentation'),
        ...(page.value.relativePath === 'index.md' ? [] : [' / ', page.value.title])
      ]),
      'doc-after': () => h('footer', {class:'site-links'}, [
        link(home, 'AI Watermark Remover'), link(home+'guides/', 'Guides'),
        link(home+'contact/', 'Contact'), link(home+'privacy-policy/', 'Privacy')
      ])
    })
  }
}
