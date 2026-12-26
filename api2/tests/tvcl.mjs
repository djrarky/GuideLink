import { wikiUrl } from '../src/tvcl/wiki.ts'

export const titles = new URL(wikiUrl).searchParams.get('titles').split('|')
export const [channels, regions] = titles
export const changes = 'Template:SkyEPGChanges'
const table = (heading, ...rows) => ['===' + heading + '===', '{|', rows.join('\n|-\n'), '|}'].join('\n')
export const included = s => '<onlyinclude>\n' + s + '\n</onlyinclude>'
const header = '! UK\n! Ire\n! Channel logo\n! Channel name'
const listing = (n, name) => '|' + n + '\n|\n|\n|' + name

// All page contents are synthetic. Include one redirect and return pages
// in reverse order, as request order is not a binding to channel numbers.
export function response() {
  const articles = {
    [regions]: '==Region mapping==\n' + table('England',
      '! Region #\n! Sky+ app region name\n! BBC One HD\n! ITV1 HD',
      '|2\n|Local\n|rowspan="2"|Example\n|Local', '|3\n|Other\n|Other'),
    [channels]: [
      '==Channels on electronic programme guide==',
      table('Entertainment & Documentaries', header, listing(101, 'Example One')),
      table('Movies', header, '|310\n|\n|{{sort|Example Cinema|file}}\n|{{CinDrama}}'),
      table('Sports', header, listing(401, 'Example Sport {{Res|UHD}}'), listing(857, 'Example Sport')),
      table('Regional & Interactive', '! UK\n! Excl.\n! Channel name',
        '|970\n|Excl. Local\n|Example One HD', '|971\n|Excl. Other\n|Example One HD'),
    ].join('\n'),
    [changes]: included(table('Upcoming', '! Date !! Region !! Devices !! Current EPG number !! Current channel name !! Type of change !! New EPG number !! New channel name',
      '! Date !! Region !! Devices !! Current EPG number !! Current channel name !! Type of change !! New EPG number !! New channel name',
      '|12/01/30||UK||{{SkyGlass}}||310||Example Cinema||Rename||||Glass only',
      '|12/01/30||UK||{{SkyQ}}||310||Example Cinema||Rename||||Next Cinema')),
    'Template:CinDrama': included('Example Cinema'),
  }
  const pages = titles.map(name => ({
    title: name === 'Template:Movies24+' ? 'Template:Movies24Plus' : name,
    revisions: [{ slots: { main: { contentmodel: 'wikitext', content: articles[name] ?? included('Unused') } } }],
  })).reverse()
  return { query: { pages, redirects: [{ from: 'Template:Movies24+', to: 'Template:Movies24Plus' }] } }
}
