// Writes lib/src/drawings.g.dart from the drawings that the owner approved, so that both have one source.
//
//   cd docs/design/login-consent && npm install
//   node apps/packages/medova_ui/tool/export_drawings.js && dart format apps/packages/medova_ui/lib/src/drawings.g.dart
const fs = require('fs'), path = require('path');
const design = path.resolve(process.argv[2] || path.join(__dirname, '../../../../docs/design/login-consent'));
const { D, building } = require(path.join(design, 'art'));
const { obj } = require(path.join(design, 'things'));

const camel = (name) => name.replace(/-+([a-z0-9])/g, (_, c) => c.toUpperCase());
const tidy = (svg) => svg.replace(/<!--.*?-->/gs, '').replace(/ (class|style)="[^"]*"/g, '').replace(/\s+/g, ' ').replace(/> </g, '><').trim();
const plain = (svg) => tidy(svg).replace(/^<svg [^>]*?(viewBox="[^"]*")[^>]*>/, '<svg xmlns="http://www.w3.org/2000/svg" $1>');
const values = (list) => list.map(([name, ...args]) => `${name}(${args.join(', ')})`).join(', ') + ';';

// Those with "mirrored" point along the line of reading. They are drawn for left to right and turn round for Arabic.
const lucide = (name) => tidy(fs.readFileSync(path.join(design, 'node_modules/lucide-static/icons', `${name}.svg`), 'utf8')).replace('currentColor', '#000');
const line = ['at-sign', 'building-2', 'calendar', 'circle-alert', 'circle-check', 'clock', 'copy', 'download', 'eye', 'eye-off', 'folder-lock',
  'hourglass', 'house', 'info', 'link', 'lock', 'log-out', 'mail', 'phone', 'plus', 'refresh-cw', 'shield-check', 'triangle-alert', 'user',
  'user-round', 'wifi-off'].map((name) => [camel(name), `'${lucide(name)}'`])
  .concat([['back', 'arrow-left'], ['forward', 'arrow-right'], ['chevron', 'chevron-right']].map(([name, icon]) => [name, `'${lucide(icon)}'`, 'mirrored: true']));

// Three colours that the widget replaces by those of a family.
const duo = { add: 'add', alert: 'alert', call: 'call', 'circle-check': 'circleCheck', clock: 'clock', computer: 'computer', device: 'device', eye: 'eye',
  'folder-heart': 'folder', hospital: 'hospital', hourglass: 'hourglass', lock: 'lock', mail: 'mail', 'shield-check': 'shield', stethoscope: 'stethoscope' };
const two = Object.entries(duo).map(([name, as]) => [as, `'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48">${tidy(D[name]('#000001', '#000002', '#000003'))}</svg>'`]);

const things = { clock: 'clock', coffee: 'coffee', eye: 'eye', folder: 'folder', glass: 'hourglass', hosp: 'hospital', key: 'key', locked: 'lockedFolder',
  phone: 'phone', rose: 'rose', shield: 'shield', steth: 'stethoscope', sun: 'sun', warn: 'warning' };
const objects = Object.entries(things).map(([name, as]) => [as, `'${plain(obj(name))}'`]);

fs.writeFileSync(path.join(__dirname, '../lib/src/drawings.g.dart'), `// Written by tool/export_drawings.js from docs/design/login-consent. Do not edit.
// The outline icons are from Lucide 1.96.0 (licenses/Lucide-ISC.txt).

/// Outline icons in one colour, for buttons, fields and navigation.
enum LineIcon {
  ${values(line)}

  const LineIcon(this.svg, {this.mirrored = false});

  final String svg;

  /// Points along the line of reading, so it turns round in Arabic.
  final bool mirrored;
}

/// Icons in two tones of one colour family, for tiles and cards.
enum DuoIcon {
  ${values(two)}

  const DuoIcon(this.svg);

  final String svg;
}

/// The large coloured drawings of headers, empty screens and success.
enum Drawing {
  ${values(objects)}

  const Drawing(this.svg);

  final String svg;
}

/// The hospital of the sign-in screens, 280 by 130.
const hospitalSceneSvg = '${plain(building(280, 130))}';
`);
