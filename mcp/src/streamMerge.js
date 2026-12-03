// Stream list merge for orbitra_update_campaign — the twin of
// mcpMergeStreamsForUpdate() in core/McpTools.php. tests/mcp_stream_merge_test.php
// runs both against the same fixtures, so the stdio server and the HTTP endpoint
// cannot drift apart.
//
// Why it exists: save_campaign replaces the whole stream list (that is what the
// editor needs). A caller that sends one stream with one field to change a
// weight used to reset every other field of that stream and to drop the streams
// it did not send.
//
//   - a stream carrying the id of a current stream is updated in place: only the
//     fields it carries change, the rest come from the stored stream;
//   - a stream without a known id is added;
//   - a second stream with an id already patched is a copy of it (what the
//     editor's "duplicate" sends);
//   - current streams that were not mentioned stay;
//   - nothing is removed unless its id is in deleteIds.

export function mergeStreamsForUpdate(current, incoming, deleteIds = []) {
  const stored = Array.isArray(current) ? current : [];
  const passed = Array.isArray(incoming) ? incoming : [];
  const byId = new Map();
  for (const s of stored) {
    const id = Number(s?.id ?? 0);
    if (id > 0) byId.set(id, s);
  }
  const remove = new Set(
    (Array.isArray(deleteIds) ? deleteIds : []).map(Number).filter((n) => Number.isInteger(n) && n > 0)
  );

  const patched = new Map(); // id -> merged stream
  const added = [];
  for (const inc of passed) {
    if (!inc || typeof inc !== 'object') continue;
    const id = Number(inc.id ?? 0);
    const base = id > 0 ? byId.get(id) : undefined;
    if (base !== undefined && !patched.has(id)) {
      patched.set(id, { ...base, ...inc });
    } else {
      const copy = { ...(base ?? {}), ...inc };
      if (base !== undefined) delete copy.id;
      added.push(copy);
    }
  }

  const out = [];
  for (const s of stored) {
    const id = Number(s?.id ?? 0);
    if (remove.has(id)) continue;
    out.push(patched.get(id) ?? s);
  }
  out.push(...added);
  return out;
}

// filters_logic of a stream being saved — the twin of
// orbitraStreamLogicForSave() in core/StreamFilters.php, which api.php applies
// on every save. What the stream says wins; then what an existing stream was
// saved with (stored); and a stream that says nothing gets OR when it is
// intercepting (a list of things to catch: one hit is enough) and AND
// otherwise. Before this the normaliser forced AND unless "or" was spelled
// out, so an interceptor added through update_campaign caught almost nobody.
export function streamLogicForSave(logic, type, stored) {
  const said = (v) => {
    const s = typeof v === 'string' ? v.trim().toLowerCase() : '';
    return s === 'or' || s === 'and' ? s : null;
  };
  return said(logic) ?? said(stored) ?? (type === 'intercepting' ? 'or' : 'and');
}
