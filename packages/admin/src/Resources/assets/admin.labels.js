/**
 * A text of the admin, in the language of the signed-in user.
 *
 * `components/script_labels.html.twig` publishes them on every admin page. The
 * English text given here is what a page without them shows.
 *
 * @param {string} name
 * @param {string} english
 * @param {Object<string, string|number>} parameters `{count: 3}` fills `%count%`
 */
export function label(name, english, parameters = {}) {
  return Object.entries(parameters).reduce(
    (text, [key, value]) => text.replaceAll(`%${key}%`, () => String(value)),
    globalThis.pwAdminLabels?.[name] ?? english,
  )
}
