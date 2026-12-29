// Written by tool/export_drawings.js from docs/design/login-consent. Do not edit.
// The outline icons are from Lucide 1.96.0 (licenses/Lucide-ISC.txt).

/// Outline icons in one colour, for buttons, fields and navigation.
enum LineIcon {
  atSign(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><circle cx="12" cy="12" r="4" /><path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8" /></svg>',
  ),
  building2(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M10 12h4" /><path d="M10 8h4" /><path d="M14 21v-3a2 2 0 0 0-4 0v3" /><path d="M6 10H4a2 2 0 0 0-2 2v7a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-2" /><path d="M6 21V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16" /></svg>',
  ),
  calendar(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M8 2v3" /><path d="M16 2v3" /><rect x="3" y="3" width="18" height="18" rx="2" /><path d="M3 9h18" /></svg>',
  ),
  circleAlert(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><circle cx="12" cy="12" r="10" /><line x1="12" x2="12" y1="8" y2="12" /><line x1="12" x2="12.01" y1="16" y2="16" /></svg>',
  ),
  circleCheck(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><circle cx="12" cy="12" r="10" /><path d="m16 9-5.5 5.5L8 12" /></svg>',
  ),
  clock(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><circle cx="12" cy="12" r="10" /><path d="M12 6v6l4 2" /></svg>',
  ),
  copy(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><rect width="14" height="14" x="8" y="8" rx="2" ry="2" /><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2" /></svg>',
  ),
  download(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M12 15V3" /><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" /><path d="m7 10 5 5 5-5" /></svg>',
  ),
  eye(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0" /><circle cx="12" cy="12" r="3" /></svg>',
  ),
  eyeOff(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M10.733 5.076a10.744 10.744 0 0 1 11.205 6.575 1 1 0 0 1 0 .696 10.8 10.8 0 0 1-1.444 2.49" /><path d="M14.084 14.158a3 3 0 0 1-4.242-4.242" /><path d="M17.479 17.499a10.75 10.75 0 0 1-15.417-5.151 1 1 0 0 1 0-.696 10.75 10.75 0 0 1 4.446-5.143" /><path d="m2 2 20 20" /></svg>',
  ),
  folderLock(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><rect width="8" height="5" x="14" y="17" rx="1" /><path d="M10 20H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h3.9a2 2 0 0 1 1.69.9l.81 1.2a2 2 0 0 0 1.67.9H20a2 2 0 0 1 2 2v2.5" /><path d="M20 17v-2a2 2 0 1 0-4 0v2" /></svg>',
  ),
  hourglass(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M5 22h14" /><path d="M5 2h14" /><path d="M17 22v-4.172a2 2 0 0 0-.586-1.414L12 12l-4.414 4.414A2 2 0 0 0 7 17.828V22" /><path d="M7 2v4.172a2 2 0 0 0 .586 1.414L12 12l4.414-4.414A2 2 0 0 0 17 6.172V2" /></svg>',
  ),
  house(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8" /><path d="M3 10a2 2 0 0 1 .709-1.528l7-6a2 2 0 0 1 2.582 0l7 6A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" /></svg>',
  ),
  info(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><circle cx="12" cy="12" r="10" /><path d="M12 16v-4" /><path d="M12 8h.01" /></svg>',
  ),
  link(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="m11 6 1.5-1.5a5 5 0 0 1 8.415 3.51A5 5 0 0 1 19.5 11.5L18 13" /><path d="m13 18-1.5 1.5a5 5 0 0 1-8.415-3.51A5 5 0 0 1 4.5 12.5L6 11" /><path d="m9 15 6-6" /></svg>',
  ),
  lock(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><rect width="18" height="11" x="3" y="11" rx="2" ry="2" /><path d="M7 11V7a5 5 0 0 1 10 0v4" /></svg>',
  ),
  logOut(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="m16 17 5-5-5-5" /><path d="M21 12H9" /><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" /></svg>',
  ),
  mail(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="m22 7-8.991 5.727a2 2 0 0 1-2.009 0L2 7" /><rect x="2" y="4" width="20" height="16" rx="2" /></svg>',
  ),
  phone(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M13.832 16.568a1 1 0 0 0 1.213-.303l.355-.465A2 2 0 0 1 17 15h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2A18 18 0 0 1 2 4a2 2 0 0 1 2-2h3a2 2 0 0 1 2 2v3a2 2 0 0 1-.8 1.6l-.468.351a1 1 0 0 0-.292 1.233 14 14 0 0 0 6.392 6.384" /></svg>',
  ),
  plus(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M5 12h14" /><path d="M12 5v14" /></svg>',
  ),
  refreshCw(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8" /><path d="M21 3v5h-5" /><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16" /><path d="M8 16H3v5" /></svg>',
  ),
  shieldCheck(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z" /><path d="m9 12 2 2 4-4" /></svg>',
  ),
  triangleAlert(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3" /><path d="M12 9v4" /><path d="M12 17h.01" /></svg>',
  ),
  user(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2" /><circle cx="12" cy="7" r="4" /></svg>',
  ),
  userRound(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><circle cx="12" cy="8" r="5" /><path d="M20 21a8 8 0 0 0-16 0" /></svg>',
  ),
  wifiOff(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M12 20h.01" /><path d="M8.5 16.429a5 5 0 0 1 7 0" /><path d="M5 12.859a10 10 0 0 1 5.17-2.69" /><path d="M19 12.859a10 10 0 0 0-2.007-1.523" /><path d="M2 8.82a15 15 0 0 1 4.177-2.643" /><path d="M22 8.82a15 15 0 0 0-11.288-3.764" /><path d="m2 2 20 20" /></svg>',
  ),
  back(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="m12 19-7-7 7-7" /><path d="M19 12H5" /></svg>',
    mirrored: true,
  ),
  forward(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="M5 12h14" /><path d="m12 5 7 7-7 7" /></svg>',
    mirrored: true,
  ),
  chevron(
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ><path d="m9 18 6-6-6-6" /></svg>',
    mirrored: true,
  );

  const LineIcon(this.svg, {this.mirrored = false});

  final String svg;

  /// Points along the line of reading, so it turns round in Arabic.
  final bool mirrored;
}

/// Icons in two tones of one colour family, for tiles and cards.
enum DuoIcon {
  add(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><circle cx="24" cy="24" r="20" fill="#000001"/><path d="M24 4A20 20 0 0 1 24 44C34 38 34 12 24 4Z" fill="#000002" opacity=".3"/><path d="M24 14V34M14 24H34" fill="none" stroke="#fff" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/></svg>',
  ),
  alert(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><path d="M24 5L45 41H3Z" fill="#000001" stroke="#000001" stroke-width="5" stroke-linejoin="round"/><path d="M24 5L45 41H24Z" fill="#000002" opacity=".35"/><path d="M24 17V28" fill="none" stroke="#fff" stroke-width="4.6" stroke-linecap="round" stroke-linejoin="round"/><circle cx="24" cy="35" r="2.8" fill="#fff"/></svg>',
  ),
  call(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><path d="M8 6H17L21 17L15 21C17 27 21 31 27 33L31 27L42 31V40C42 43 40 44 37 44C20 43 5 28 4 11C4 8 5 6 8 6Z" fill="#000001" /><path d="M28 6C36 7 41 12 42 20M28 13C32 14 34 16 35 20" fill="none" stroke="#000003" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round"/></svg>',
  ),
  circleCheck(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><circle cx="24" cy="24" r="20" fill="#000001"/><path d="M24 4A20 20 0 0 1 24 44C34 38 34 12 24 4Z" fill="#000002" opacity=".3"/><path d="M15 24L21.5 31L34 17" fill="none" stroke="#fff" stroke-width="4.4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
  ),
  clock(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><circle cx="24" cy="24" r="20" fill="#000001"/><circle cx="24" cy="24" r="14.5" fill="#fff"/><path d="M24 24V9.5A14.5 14.5 0 0 1 36.5 31.2Z" fill="#000003" /><path d="M24 15V24L31 28" fill="none" stroke="#000002" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/><circle cx="24" cy="24" r="2.4" fill="#000002"/></svg>',
  ),
  computer(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><rect x="4" y="6" width="40" height="28" rx="4" fill="#000002" /><rect x="7" y="9" width="34" height="22" rx="2" fill="#fff" /><rect x="10" y="12" width="14" height="9" rx="2" fill="#000001" /><rect x="27" y="12" width="11" height="3" rx="1.5" fill="#000003" /><rect x="27" y="18" width="8" height="3" rx="1.5" fill="#000003" /><rect x="10" y="24" width="28" height="3" rx="1.5" fill="#000003" /><rect x="20" y="34" width="8" height="6" rx="0" fill="#000002" /><rect x="13" y="39" width="22" height="4" rx="2" fill="#000001" /></svg>',
  ),
  device(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><rect x="12" y="2" width="24" height="44" rx="6" fill="#000002" /><rect x="15" y="7" width="18" height="31" rx="2.5" fill="#fff" /><rect x="17" y="10" width="14" height="11" rx="2.5" fill="#000001" /><rect x="17" y="24" width="14" height="3" rx="1.5" fill="#000003" /><rect x="17" y="30" width="9" height="3" rx="1.5" fill="#000003" /><circle cx="24" cy="42" r="1.6" fill="#000003"/></svg>',
  ),
  eye(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><path d="M2 24C8 13 16 9 24 9S40 13 46 24C40 35 32 39 24 39S8 35 2 24Z" fill="#fff" stroke="#000001" stroke-width="3.2" stroke-linejoin="round"/><circle cx="24" cy="24" r="10" fill="#000001"/><circle cx="24" cy="24" r="5" fill="#000002"/><circle cx="27.5" cy="20.5" r="2.4" fill="#fff"/></svg>',
  ),
  folder(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><path d="M4 12A4 4 0 0 1 8 8H18L22 13H40A4 4 0 0 1 44 17V24H4Z" fill="#000002" /><rect x="9" y="11" width="30" height="20" rx="2.5" fill="#fff" /><path d="M4 20H44V38A4 4 0 0 1 40 42H8A4 4 0 0 1 4 38Z" fill="#000001" /><path d="M24 38C17 33.5 14.5 30.5 14.5 27.5C14.5 25 16.5 23.5 18.7 23.5C21 23.5 23 25 24 27C25 25 27 23.5 29.3 23.5C31.5 23.5 33.5 25 33.5 27.5C33.5 30.5 31 33.5 24 38Z" fill="#fff" /></svg>',
  ),
  hospital(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><rect x="3" y="20" width="14" height="24" rx="2.5" fill="#000003" /><rect x="31" y="20" width="14" height="24" rx="2.5" fill="#000003" /><rect x="12" y="5" width="24" height="39" rx="3" fill="#000001" /><path d="M22 10H26V14H30V18H26V22H22V18H18V14H22Z" fill="#fff" /><rect x="17" y="26" width="4" height="5" rx="1" fill="#000003" /><rect x="27" y="26" width="4" height="5" rx="1" fill="#000003" /><rect x="7" y="25" width="4" height="5" rx="1" fill="#fff" /><rect x="7" y="33" width="4" height="5" rx="1" fill="#fff" /><rect x="37" y="25" width="4" height="5" rx="1" fill="#fff" /><rect x="37" y="33" width="4" height="5" rx="1" fill="#fff" /><path d="M19 44V37A2 2 0 0 1 21 35H27A2 2 0 0 1 29 37V44Z" fill="#000002" /></svg>',
  ),
  hourglass(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><path d="M12 8H36C36 18 28 20 28 24S36 30 36 40H12C12 30 20 28 20 24S12 18 12 8Z" fill="#fff" stroke="#000001" stroke-width="3"/><path d="M16 14H32C30 19 26 20 24 24C22 20 18 19 16 14Z" fill="#000003" /><path d="M14 38C15 33 20 32 24 29C28 32 33 33 34 38Z" fill="#000001" /><rect x="8" y="3" width="32" height="7" rx="3" fill="#000002" /><rect x="8" y="38" width="32" height="7" rx="3" fill="#000002" /></svg>',
  ),
  lock(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><path d="M14 22V15A10 10 0 0 1 34 15V22" fill="none" stroke="#000002" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/><rect x="8" y="20" width="32" height="24" rx="6" fill="#000001" /><path d="M24 20H34A6 6 0 0 1 40 26V38A6 6 0 0 1 34 44H24Z" fill="#000002" opacity=".3"/><circle cx="24" cy="30" r="4" fill="#fff"/><path d="M24 31V37" fill="none" stroke="#fff" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
  ),
  mail(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><rect x="3" y="10" width="42" height="30" rx="5" fill="#000001" /><path d="M5 13L24 28L43 13Q42 10 39 10H9Q6 10 5 13Z" fill="#000003" /><path d="M5 13L24 28L43 13" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/><circle cx="40" cy="10" r="6" fill="#D9483B"/></svg>',
  ),
  shield(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><path d="M24 3L41 9V22C41 33 34 41 24 45C14 41 7 33 7 22V9Z" fill="#000001" /><path d="M24 3L41 9V22C41 33 34 41 24 45Z" fill="#000002" opacity=".45"/><path d="M16 24L22 30L33 18" fill="none" stroke="#fff" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
  ),
  stethoscope(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><path d="M20 26V32A9 9 0 0 0 38 32V27" fill="none" stroke="#000003" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/><path d="M11 9V17A9 9 0 0 0 29 17V9" fill="none" stroke="#000001" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/><rect x="7" y="5" width="8" height="6" rx="3" fill="#000002" /><rect x="25" y="5" width="8" height="6" rx="3" fill="#000002" /><circle cx="38" cy="22" r="7" fill="#000001"/><circle cx="38" cy="22" r="3" fill="#fff"/></svg>',
  );

  const DuoIcon(this.svg);

  final String svg;
}

/// The large coloured drawings of headers, empty screens and success.
enum Drawing {
  clock(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t1a" x2="1" y2="1"><stop stop-color="#FFD873"/><stop offset="1" stop-color="#F2A02C"/></linearGradient></defs><ellipse cx="60" cy="114" rx="40" ry="5" fill="#482EB4" opacity=".14"/><circle cx="60" cy="58" r="50" fill="url(#t1a)"/><circle cx="60" cy="58" r="38" fill="#fff"/><path d="M60 32V58L78 68" fill="none" stroke="#7A4A20" stroke-width="7" stroke-linecap="round" stroke-linejoin="round" /><circle cx="60" cy="58" r="5" fill="#D9694F"/></svg>',
  ),
  coffee(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t2a" x2="1" y2="1"><stop stop-color="#FFFFFF"/><stop offset="1" stop-color="#E4DFF2"/></linearGradient></defs><ellipse cx="60" cy="114" rx="40" ry="5" fill="#482EB4" opacity=".14"/><path d="M42 30C36 22 48 18 42 8M60 30C54 22 66 18 60 8" fill="none" stroke="#B9B1D6" stroke-width="5" stroke-linecap="round" stroke-linejoin="round" /><path d="M84 52H92A14 14 0 0 1 92 80H82" fill="none" stroke="#CFC7E6" stroke-width="8" stroke-linecap="round" stroke-linejoin="round" /><path d="M18 42H86V78A24 24 0 0 1 62 102H42A24 24 0 0 1 18 78Z" fill="url(#t2a)" stroke="#CFC7E6" stroke-width="3"/><ellipse cx="52" cy="43" rx="33" ry="8" fill="#7A4A20"/><ellipse cx="48" cy="42" rx="14" ry="3" fill="#B37A42"/><path d="M44 66C44 60 52 60 52 66C52 60 60 60 60 66C60 73 52 78 52 78S44 73 44 66Z" fill="#D9694F" /></svg>',
  ),
  eye(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t3a" x2="1" y2="1"><stop stop-color="#8672DA"/><stop offset="1" stop-color="#482EB4"/></linearGradient><linearGradient id="t3b" x2="1" y2="1"><stop stop-color="#FFFFFF"/><stop offset="1" stop-color="#E6E1F5"/></linearGradient></defs><path d="M4 60C20 30 40 20 60 20S100 30 116 60C100 90 80 100 60 100S20 90 4 60Z" fill="url(#t3b)" stroke="#5333D0" stroke-width="5" stroke-linejoin="round"/><circle cx="60" cy="60" r="29" fill="url(#t3a)"/><path d="M77 60L85 60" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M75.70595205269187 66.50561835020653L83.09698831278217 69.56708580912725" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M72.0208152801713 72.0208152801713L77.67766952966369 77.67766952966369" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M66.50561835020653 75.70595205269187L69.56708580912725 83.09698831278217" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M60 77L60 85" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M53.494381649793475 75.70595205269187L50.43291419087276 83.09698831278217" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M47.979184719828694 72.0208152801713L42.32233047033631 77.67766952966369" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M44.29404794730813 66.50561835020653L36.90301168721783 69.56708580912725" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M43 60L35 60" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M44.29404794730812 53.494381649793475L36.90301168721783 50.43291419087276" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M47.97918471982869 47.979184719828694L42.32233047033631 42.32233047033631" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M53.49438164979347 44.29404794730813L50.432914190872744 36.90301168721784" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M60 43L59.99999999999999 35" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M66.50561835020653 44.29404794730813L69.56708580912725 36.903011687217834" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M72.0208152801713 47.97918471982869L77.67766952966369 42.32233047033631" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><path d="M75.70595205269187 53.49438164979346L83.09698831278216 50.43291419087274" fill="none" stroke="#CFC5F5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/><circle cx="60" cy="60" r="14" fill="#1D1540"/><circle cx="70" cy="49" r="6.500" fill="#fff"/><circle cx="52" cy="69" r="3" fill="#fff" opacity=".6"/><path d="M22 27L15 17M42 16L38 5M78 16L82 5M98 27L105 17" fill="none" stroke="#5333D0" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round" /></svg>',
  ),
  folder(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t4a" x2="1" y2="1"><stop stop-color="#8672DA"/><stop offset="1" stop-color="#482EB4"/></linearGradient></defs><path d="M8 26A9 9 0 0 1 17 17H44L55 29H103A9 9 0 0 1 112 38V76H8Z" fill="#38238F" /><rect x="20" y="30" width="80" height="48" rx="5" fill="#fff"/><path d="M30 41H74" fill="none" stroke="#D5CCF6" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" /><path d="M4 48H116V96A10 10 0 0 1 106 106H14A10 10 0 0 1 4 96Z" fill="url(#t4a)" /><path d="M60 97C43 86 35 78 35 69C35 62 40 58 46 58C52 58 57 61 60 67C63 61 68 58 74 58C80 58 85 62 85 69C85 78 77 86 60 97Z" fill="#fff" /></svg>',
  ),
  hourglass(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t5a" x2="1" y2="1"><stop stop-color="#FFD873"/><stop offset="1" stop-color="#F2A02C"/></linearGradient></defs><ellipse cx="60" cy="114" rx="40" ry="5" fill="#482EB4" opacity=".14"/><path d="M28 16H92C92 42 70 46 70 58S92 76 92 102H28C28 76 50 70 50 58S28 42 28 16Z" fill="#F4F1FD" stroke="#B9B1D6" stroke-width="5"/><path d="M38 34H82C78 46 66 48 60 58C54 48 42 46 38 34Z" fill="url(#t5a)" /><path d="M34 98C36 84 50 82 60 72C70 82 84 84 86 98Z" fill="url(#t5a)" /><path d="M60 60V72" fill="none" stroke="#F2A02C" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round" /><rect x="18" y="4" width="84" height="15" rx="7" fill="#5F43D2"/><rect x="18" y="98" width="84" height="15" rx="7" fill="#5F43D2"/></svg>',
  ),
  hospital(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t6a" x2="1" y2="1"><stop stop-color="#8672DA"/><stop offset="1" stop-color="#482EB4"/></linearGradient></defs><ellipse cx="60" cy="114" rx="40" ry="5" fill="#482EB4" opacity=".14"/><rect x="6" y="46" width="34" height="64" rx="5" fill="#CFC5F5"/><rect x="80" y="46" width="34" height="64" rx="5" fill="#CFC5F5"/><rect x="30" y="10" width="60" height="100" rx="7" fill="url(#t6a)"/><path d="M55 20H65V29H74V39H65V48H55V39H46V29H55Z" fill="#fff" /><rect x="40" y="58" width="9" height="11" rx="2" fill="#FFE3A1"/><rect x="56" y="58" width="9" height="11" rx="2" fill="#FFE3A1"/><rect x="72" y="58" width="9" height="11" rx="2" fill="#FFE3A1"/><rect x="13" y="56" width="7" height="10" rx="2" fill="#fff"/><rect x="26" y="56" width="7" height="10" rx="2" fill="#fff"/><rect x="13" y="74" width="7" height="10" rx="2" fill="#fff"/><rect x="26" y="74" width="7" height="10" rx="2" fill="#fff"/><rect x="90" y="56" width="7" height="10" rx="2" fill="#fff"/><rect x="90" y="74" width="7" height="10" rx="2" fill="#fff"/><rect x="102" y="56" width="7" height="10" rx="2" fill="#fff"/><rect x="102" y="74" width="7" height="10" rx="2" fill="#fff"/><path d="M48 110V88A6 6 0 0 1 54 82H66A6 6 0 0 1 72 88V110Z" fill="#FFE3A1"/></svg>',
  ),
  key(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t7a" x2="1" y2="1"><stop stop-color="#FFD873"/><stop offset="1" stop-color="#F2A02C"/></linearGradient></defs><path d="M52 68L104 16M84 36L100 52M68 52L82 66" fill="none" stroke="#E8932B" stroke-width="13" stroke-linecap="round" stroke-linejoin="round" /><circle cx="38" cy="82" r="30" fill="url(#t7a)"/><circle cx="38" cy="82" r="12" fill="#fff"/><path d="M16 76Q19 62 32 59" fill="none" stroke="#fff" stroke-width="5" stroke-linecap="round" stroke-linejoin="round" opacity=".7"/></svg>',
  ),
  lockedFolder(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t8a" x2="1" y2="1"><stop stop-color="#8672DA"/><stop offset="1" stop-color="#482EB4"/></linearGradient></defs><path d="M8 26A9 9 0 0 1 17 17H44L55 29H103A9 9 0 0 1 112 38V76H8Z" fill="#38238F" /><rect x="20" y="30" width="80" height="48" rx="5" fill="#fff"/><path d="M4 48H116V96A10 10 0 0 1 106 106H14A10 10 0 0 1 4 96Z" fill="url(#t8a)" /><path d="M50 72V64A10 10 0 0 1 70 64V72" fill="none" stroke="#FFD873" stroke-width="6" stroke-linecap="round" stroke-linejoin="round" /><rect x="42" y="70" width="36" height="27" rx="7" fill="#F2B84B"/><circle cx="60" cy="83" r="4" fill="#7A4A20"/></svg>',
  ),
  phone(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t9a" x2="1" y2="1"><stop stop-color="#5F43D2"/><stop offset="1" stop-color="#482EB4"/></linearGradient><linearGradient id="t9b" x2="1" y2="1"><stop stop-color="#FFFFFF"/><stop offset="1" stop-color="#EFEBFB"/></linearGradient></defs><rect x="26" y="-6" width="68" height="128" rx="14" fill="#241943"/><rect x="31" y="-1" width="58" height="118" rx="10" fill="url(#t9b)"/><rect x="50" y="3" width="20" height="4" rx="2" fill="#241943"/><rect x="36" y="13" width="48" height="40" rx="7" fill="url(#t9a)"/><path d="M57 21H63V29H71V35H63V43H57V35H49V29H57Z" fill="#fff" /><rect x="36" y="58" width="48" height="9" rx="4.500" fill="#D5CCF6"/><rect x="36" y="72" width="10" height="9" rx="2.500" fill="#E1DAF8"/><rect x="48.6" y="72" width="10" height="9" rx="2.500" fill="#E1DAF8"/><rect x="61.2" y="72" width="10" height="9" rx="2.500" fill="#E1DAF8"/><rect x="73.8" y="72" width="10" height="9" rx="2.500" fill="#E1DAF8"/><rect x="36" y="84" width="10" height="9" rx="2.500" fill="#E1DAF8"/><rect x="48.6" y="84" width="10" height="9" rx="2.500" fill="#E08A2E"/><rect x="61.2" y="84" width="10" height="9" rx="2.500" fill="#E1DAF8"/><rect x="73.8" y="84" width="10" height="9" rx="2.500" fill="#E1DAF8"/><rect x="36" y="99" width="48" height="12" rx="6" fill="#5F43D2"/><path d="M56 105L59 108L65 102" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" /><g transform="translate(74 62)"><circle cx="22" cy="22" r="22" fill="#fff"/><circle cx="22" cy="22" r="18.500" fill="#E08A2E"/><path d="M22 11V22L30 27" fill="none" stroke="#fff" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" /></g></svg>',
  ),
  rose(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t10a" x2="1" y2="1"><stop stop-color="#F3A9A6"/><stop offset="1" stop-color="#C9606A"/></linearGradient></defs><path d="M60 62C60 82 60 96 58 116" fill="none" stroke="#2F7D52" stroke-width="5.5" stroke-linecap="round" stroke-linejoin="round" /><path d="M60 94C44 92 34 82 32 70C48 70 58 80 60 94Z" fill="#48A06F" /><path d="M60 104C76 100 86 90 88 78C72 78 62 90 60 104Z" fill="#2F7D52" /><ellipse cx="60" cy="19" rx="17" ry="18" fill="url(#t10a)" stroke="#fff" stroke-width="1.500" transform="rotate(0 60 40)"/><ellipse cx="60" cy="19" rx="17" ry="18" fill="url(#t10a)" stroke="#fff" stroke-width="1.500" transform="rotate(72 60 40)"/><ellipse cx="60" cy="19" rx="17" ry="18" fill="url(#t10a)" stroke="#fff" stroke-width="1.500" transform="rotate(144 60 40)"/><ellipse cx="60" cy="19" rx="17" ry="18" fill="url(#t10a)" stroke="#fff" stroke-width="1.500" transform="rotate(216 60 40)"/><ellipse cx="60" cy="19" rx="17" ry="18" fill="url(#t10a)" stroke="#fff" stroke-width="1.500" transform="rotate(288 60 40)"/><circle cx="60" cy="40" r="11.500" fill="#F8CB66"/><circle cx="56.500" cy="37" r="3" fill="#fff" opacity=".7"/></svg>',
  ),
  shield(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t11a" x2="1" y2="1"><stop stop-color="#8672DA"/><stop offset="1" stop-color="#482EB4"/></linearGradient></defs><path d="M60 4L106 20V56C106 86 86 106 60 116C34 106 14 86 14 56V20Z" fill="url(#t11a)" /><path d="M60 4L106 20V56C106 86 86 106 60 116Z" fill="#2F1C85" opacity=".28"/><path d="M60 18L93 30V56C93 78 79 92 60 101C41 92 27 78 27 56V30Z" fill="#fff" opacity=".18"/><path d="M39 60L54 75L82 44" fill="none" stroke="#fff" stroke-width="10" stroke-linecap="round" stroke-linejoin="round" /></svg>',
  ),
  stethoscope(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t12a" x2="1" y2="1"><stop stop-color="#8672DA"/><stop offset="1" stop-color="#482EB4"/></linearGradient><linearGradient id="t12b" x2="1" y2="1"><stop stop-color="#F8F7FD"/><stop offset="1" stop-color="#B9B1D6"/></linearGradient></defs><path d="M28 14C20 14 18 20 18 28V44A24 24 0 0 0 66 44V28C66 20 64 14 56 14" fill="none" stroke="#482EB4" stroke-width="7" stroke-linecap="round" stroke-linejoin="round" /><path d="M28 14C20 14 18 20 18 28V44A24 24 0 0 0 66 44V28C66 20 64 14 56 14" fill="none" stroke="#8672DA" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /><path d="M42 68V82A25 25 0 0 0 92 82V68" fill="none" stroke="#482EB4" stroke-width="7" stroke-linecap="round" stroke-linejoin="round" /><path d="M42 68V82A25 25 0 0 0 92 82V68" fill="none" stroke="#8672DA" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /><rect x="24" y="8" width="11" height="12" rx="5" fill="#2B2740"/><rect x="49" y="8" width="11" height="12" rx="5" fill="#2B2740"/><circle cx="92" cy="52" r="18" fill="url(#t12b)" stroke="#6F6894" stroke-width="2"/><circle cx="92" cy="52" r="11.500" fill="#fff"/><circle cx="92" cy="52" r="7" fill="url(#t12a)"/><path d="M81 46Q84 40 90 38.500" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" /></svg>',
  ),
  sun(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t13a" x2="1" y2="1"><stop stop-color="#FFD873"/><stop offset="1" stop-color="#F2A02C"/></linearGradient></defs><rect x="55" y="6" width="10" height="20" rx="5" fill="#F2A02C" transform="rotate(0 60 60)"/><rect x="55" y="6" width="10" height="20" rx="5" fill="#F2A02C" transform="rotate(45 60 60)"/><rect x="55" y="6" width="10" height="20" rx="5" fill="#F2A02C" transform="rotate(90 60 60)"/><rect x="55" y="6" width="10" height="20" rx="5" fill="#F2A02C" transform="rotate(135 60 60)"/><rect x="55" y="6" width="10" height="20" rx="5" fill="#F2A02C" transform="rotate(180 60 60)"/><rect x="55" y="6" width="10" height="20" rx="5" fill="#F2A02C" transform="rotate(225 60 60)"/><rect x="55" y="6" width="10" height="20" rx="5" fill="#F2A02C" transform="rotate(270 60 60)"/><rect x="55" y="6" width="10" height="20" rx="5" fill="#F2A02C" transform="rotate(315 60 60)"/><circle cx="60" cy="60" r="29" fill="url(#t13a)"/><circle cx="51" cy="50" r="7" fill="#fff" opacity=".45"/></svg>',
  ),
  warning(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -8 132 132"><defs><linearGradient id="t14a" x2="1" y2="1"><stop stop-color="#FFD873"/><stop offset="1" stop-color="#F2A02C"/></linearGradient></defs><ellipse cx="60" cy="114" rx="40" ry="5" fill="#482EB4" opacity=".14"/><path d="M60 14L110 100H10Z" fill="url(#t14a)" stroke="#F2A02C" stroke-width="12" stroke-linejoin="round"/><path d="M60 44V70" fill="none" stroke="#7A4A20" stroke-width="10" stroke-linecap="round" stroke-linejoin="round" /><circle cx="60" cy="87" r="6" fill="#7A4A20"/></svg>',
  );

  const Drawing(this.svg);

  final String svg;
}

/// The hospital of the sign-in screens, 280 by 130.
const hospitalSceneSvg =
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 280 130"><defs><linearGradient id="h1s" x2="0" y2="1"><stop stop-color="#7560D6"/><stop offset="1" stop-color="#FFE3D3"/></linearGradient><linearGradient id="h1g" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#5FA9BF"/><stop offset="1" stop-color="#A9DBE6"/></linearGradient><linearGradient id="h1m" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#FFFFFF"/><stop offset="1" stop-color="#E3EEE8"/></linearGradient></defs><rect width="280" height="130" fill="url(#h1s)"/><circle cx="236" cy="26" r="17" fill="#fff" opacity=".4"/><circle cx="236" cy="26" r="11" fill="#FFE7A6"/><g fill="#fff" opacity=".85"><path d="M22 32a7 7 0 0 1 13-3a6 6 0 0 1 11 3a4 4 0 0 1 0 8H24a4 4 0 0 1-2-8Z"/><path d="M196 46a5 5 0 0 1 9-2a5 5 0 0 1 9 2a3 3 0 0 1 0 6h-17a3 3 0 0 1-1-6Z"/></g><path d="M0 100C40 84 70 92 110 96S220 82 280 98V130H0Z" fill="#C2B6EA" opacity=".55"/><rect x="36" y="58" width="74" height="56" fill="#D9D1F3"/><rect x="36" y="55" width="74" height="4" fill="#C2B6EA"/><rect x="182" y="66" width="64" height="48" fill="#D9D1F3"/><rect x="182" y="63" width="64" height="4" fill="#C2B6EA"/><rect x="43" y="64" width="14" height="9" rx="1.4" fill="url(#h1g)"/><path d="M50 64V73" stroke="#fff" stroke-width=".9"/><rect x="64" y="64" width="14" height="9" rx="1.4" fill="url(#h1g)"/><path d="M71 64V73" stroke="#fff" stroke-width=".9"/><rect x="85" y="64" width="14" height="9" rx="1.4" fill="url(#h1g)"/><path d="M92 64V73" stroke="#fff" stroke-width=".9"/><rect x="43" y="79" width="14" height="9" rx="1.4" fill="url(#h1g)"/><path d="M50 79V88" stroke="#fff" stroke-width=".9"/><rect x="64" y="79" width="14" height="9" rx="1.4" fill="url(#h1g)"/><path d="M71 79V88" stroke="#fff" stroke-width=".9"/><rect x="85" y="79" width="14" height="9" rx="1.4" fill="url(#h1g)"/><path d="M92 79V88" stroke="#fff" stroke-width=".9"/><rect x="43" y="94" width="14" height="9" rx="1.4" fill="url(#h1g)"/><path d="M50 94V103" stroke="#fff" stroke-width=".9"/><rect x="64" y="94" width="14" height="9" rx="1.4" fill="url(#h1g)"/><path d="M71 94V103" stroke="#fff" stroke-width=".9"/><rect x="85" y="94" width="14" height="9" rx="1.4" fill="url(#h1g)"/><path d="M92 94V103" stroke="#fff" stroke-width=".9"/><rect x="193" y="73" width="12" height="9" rx="1.4" fill="url(#h1g)"/><path d="M199 73V82" stroke="#fff" stroke-width=".9"/><rect x="210" y="73" width="12" height="9" rx="1.4" fill="url(#h1g)"/><path d="M216 73V82" stroke="#fff" stroke-width=".9"/><rect x="227" y="73" width="12" height="9" rx="1.4" fill="url(#h1g)"/><path d="M233 73V82" stroke="#fff" stroke-width=".9"/><rect x="193" y="89" width="12" height="9" rx="1.4" fill="url(#h1g)"/><path d="M199 89V98" stroke="#fff" stroke-width=".9"/><rect x="210" y="89" width="12" height="9" rx="1.4" fill="url(#h1g)"/><path d="M216 89V98" stroke="#fff" stroke-width=".9"/><rect x="227" y="89" width="12" height="9" rx="1.4" fill="url(#h1g)"/><path d="M233 89V98" stroke="#fff" stroke-width=".9"/><rect x="102" y="24" width="88" height="90" fill="url(#h1m)"/><rect x="99" y="20" width="94" height="5" rx="1" fill="#5F43D2"/><rect x="132" y="28" width="28" height="22" rx="4" fill="#5F43D2"/><path d="M143.500 32h5v4.500h4.500v5h-4.500v4.500h-5v-4.500h-4.500v-5h4.500Z" fill="#fff"/><rect x="109" y="32" width="8" height="13" rx="1.4" fill="url(#h1g)"/><path d="M113 32V45" stroke="#fff" stroke-width=".9"/><rect x="164" y="32" width="8" height="13" rx="1.4" fill="url(#h1g)"/><path d="M168 32V45" stroke="#fff" stroke-width=".9"/><rect x="120" y="32" width="8" height="13" rx="1.4" fill="url(#h1g)"/><path d="M124 32V45" stroke="#fff" stroke-width=".9"/><rect x="175" y="32" width="8" height="13" rx="1.4" fill="url(#h1g)"/><path d="M179 32V45" stroke="#fff" stroke-width=".9"/><rect x="109" y="55" width="11.5" height="9" rx="1.4" fill="url(#h1g)"/><path d="M114.75 55V64" stroke="#fff" stroke-width=".9"/><rect x="124.5" y="55" width="11.5" height="9" rx="1.4" fill="url(#h1g)"/><path d="M130.25 55V64" stroke="#fff" stroke-width=".9"/><rect x="140" y="55" width="11.5" height="9" rx="1.4" fill="url(#h1g)"/><path d="M145.75 55V64" stroke="#fff" stroke-width=".9"/><rect x="155.5" y="55" width="11.5" height="9" rx="1.4" fill="url(#h1g)"/><path d="M161.25 55V64" stroke="#fff" stroke-width=".9"/><rect x="171" y="55" width="11.5" height="9" rx="1.4" fill="url(#h1g)"/><path d="M176.75 55V64" stroke="#fff" stroke-width=".9"/><rect x="109" y="70" width="11.5" height="9" rx="1.4" fill="url(#h1g)"/><path d="M114.75 70V79" stroke="#fff" stroke-width=".9"/><rect x="124.5" y="70" width="11.5" height="9" rx="1.4" fill="url(#h1g)"/><path d="M130.25 70V79" stroke="#fff" stroke-width=".9"/><rect x="140" y="70" width="11.5" height="9" rx="1.4" fill="url(#h1g)"/><path d="M145.75 70V79" stroke="#fff" stroke-width=".9"/><rect x="155.5" y="70" width="11.5" height="9" rx="1.4" fill="url(#h1g)"/><path d="M161.25 70V79" stroke="#fff" stroke-width=".9"/><rect x="171" y="70" width="11.5" height="9" rx="1.4" fill="url(#h1g)"/><path d="M176.75 70V79" stroke="#fff" stroke-width=".9"/><rect x="122" y="86" width="48" height="4" rx="1" fill="#5F43D2"/><rect x="128" y="90" width="36" height="24" fill="#4D93A8"/><path d="M146 90V114M137 90V114M155 90V114" stroke="#fff" stroke-width="1.200"/><path d="M130 112L140 92H146L136 112Z" fill="#fff" opacity=".25"/><rect y="113" width="280" height="17" fill="#7DB08F"/><path d="M126 113H166L186 130H106Z" fill="#E9EFEA"/><path d="M0 122H104M190 122H280" stroke="#99C5A8" stroke-width="2"/><g transform="translate(198 96)"><rect x="0" y="0" width="30" height="16" rx="2.500" fill="#fff" stroke="#C9D8CF"/><path d="M30 4H37L42 10V16H30Z" fill="#fff" stroke="#C9D8CF"/><path d="M32 6H36.500L39.500 10H32Z" fill="#7FB9CB"/><rect x="0" y="10" width="42" height="2.600" fill="#D9483B"/><path d="M13 2.500h3v2.500h2.500v3h-2.500v2h-3v-2h-2.500v-3h2.500Z" fill="#D9483B"/><rect x="24" y="-3" width="6" height="3" rx="1" fill="#2E86AB"/><circle cx="9" cy="17" r="4" fill="#2B2740"/><circle cx="9" cy="17" r="1.600" fill="#C9D8CF"/><circle cx="33" cy="17" r="4" fill="#2B2740"/><circle cx="33" cy="17" r="1.600" fill="#C9D8CF"/></g><g transform="translate(22 116) scale(1.05)"><path d="M-2 0C-1 -14 0 -24 2 -34L5 -33C4 -22 4 -12 4 0Z" fill="#8A6A4A"/><g fill="#2F7D52"><path d="M3 -34C-6 -44 -18 -42 -22 -32C-14 -37 -6 -36 3 -33Z"/><path d="M3 -34C12 -45 24 -42 28 -32C20 -37 12 -36 3 -33Z"/></g><g fill="#48A06F"><path d="M3 -34C-4 -36 -15 -32 -16 -20C-10 -28 -4 -31 3 -33Z"/><path d="M3 -34C10 -36 21 -32 22 -20C16 -28 10 -31 3 -33Z"/><path d="M3 -34C-2 -46 -10 -50 -16 -48C-8 -46 -2 -42 3 -33C6 -44 12 -50 20 -49C12 -46 8 -41 3 -33Z"/></g></g><g transform="translate(262 117) scale(0.95)"><path d="M-2 0C-1 -14 0 -24 2 -34L5 -33C4 -22 4 -12 4 0Z" fill="#8A6A4A"/><g fill="#2F7D52"><path d="M3 -34C-6 -44 -18 -42 -22 -32C-14 -37 -6 -36 3 -33Z"/><path d="M3 -34C12 -45 24 -42 28 -32C20 -37 12 -36 3 -33Z"/></g><g fill="#48A06F"><path d="M3 -34C-4 -36 -15 -32 -16 -20C-10 -28 -4 -31 3 -33Z"/><path d="M3 -34C10 -36 21 -32 22 -20C16 -28 10 -31 3 -33Z"/><path d="M3 -34C-2 -46 -10 -50 -16 -48C-8 -46 -2 -42 3 -33C6 -44 12 -50 20 -49C12 -46 8 -41 3 -33Z"/></g></g><g fill="#4C9A6C"><ellipse cx="60" cy="113" rx="11" ry="6"/><ellipse cx="78" cy="114" rx="9" ry="5"/></g></svg>';
