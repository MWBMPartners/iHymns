/**
 * A pretend church-service server for the leader-console tests (#2423, review round 3).
 *
 * ELI5: holds ONE "where the service is now" record. A send (service_broadcast) replaces it, the way the real server does, and
 * service_code_current reads it back in the same shape. Several leader consoles can share one of these, which is how the tests
 * stand in for two leader devices on the same service.
 */
export function createPretendService() {
    const srv = {
        current: { songId: null, componentIndex: null, run: null, revision: 0 },
        sentBodies: [],
        /** Apply a broadcast body the way the server stores it. */
        apply(body) {
            const revision = srv.current.revision + 1;
            const run = body && body.state && body.state.run ? body.state.run : null;
            srv.current = {
                songId: body.songId || null,
                componentIndex: (body.componentIndex === undefined) ? null : body.componentIndex,
                run: run ? {
                    position: run.position, total: run.total,
                    currentKind: run.current && run.current.kind === 'cue' ? 'cue' : 'song',
                    currentLabel: run.current && run.current.kind === 'cue' ? String(run.current.label || '') : '',
                } : null,
                revision: revision,
            };
        },
        /** service_broadcast as the server answers it: a body with an out-of-date expectedRevision is refused (#2436). */
        broadcast(body) {
            srv.sentBodies.push(JSON.parse(JSON.stringify(body)));
            if ('expectedRevision' in body && body.expectedRevision !== srv.current.revision) {
                return { ok: false, reason: 'state_moved', error: 'x' };
            }
            srv.apply(body);
            return { ok: true, revision: srv.current.revision };
        },
        /** The answer to service_code_current. */
        read() { return { ok: true, code: 'ABCD23', current: JSON.parse(JSON.stringify(srv.current)) }; },
    };
    return srv;
}
