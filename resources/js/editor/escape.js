/**
 * Escaping for values interpolated into HTML strings (text and quoted
 * attributes). Record names, titles and URLs come from other users.
 */
export function escapeHtml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

/** Reverses escapeHtml for a value read back out of an attribute string. */
export function unescapeHtml(value) {
  return String(value ?? '')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&#0?39;/g, "'")
    .replace(/&amp;/g, '&');
}

/** Colour for an inline style: anything able to end the declaration is dropped. */
export function safeCssColor(value, fallback = '') {
  const color = String(value ?? '').trim();
  return color !== '' && !/[;"'<>{}\\]|url\s*\(/i.test(color) ? color : fallback;
}

/** Text of an HTML fragment, without running or loading anything in it. */
export function htmlToText(html) {
  return new DOMParser().parseFromString(String(html ?? ''), 'text/html').body.textContent.trim();
}

/**
 * Stored embed markup for a preview: the media elements stay, code does not.
 * innerHTML runs inline handlers such as <img onerror>, and the markup may come
 * from another author.
 */
export function withoutScripts(html) {
  const { body } = new DOMParser().parseFromString(String(html ?? ''), 'text/html');
  body.querySelectorAll('script, object, embed, base, meta, link').forEach((el) => el.remove());
  body.querySelectorAll('*').forEach((el) => {
    Array.from(el.attributes).forEach(({ name, value }) => {
      const url = value.replace(/[\u0000-\u0020]/g, '');
      // The admin runs Alpine, which executes x-*, @event and :binding attributes.
      if (/^(on|x-|@|:)/i.test(name) || name === 'srcdoc' || /^(javascript|vbscript):/i.test(url)) el.removeAttribute(name);
    });
  });
  return body.innerHTML;
}
