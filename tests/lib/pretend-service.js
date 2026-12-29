/**
 * A pretend church-service server for the leader-console tests (#2423, review round 3).
 *
 * ELI5: holds ONE "where the service is now" record. A send (service_broadcast) replaces it, the way the real server does, and
 * service_code_current reads it back in the same shape. Several leader consoles can share one of these, which is how the tests
 * stand in for two leader devices on the same service.
 */
export function createPretendService() {
    const srv = {
        current: { songId: null, componentIndex: null, run: null },
        sentBodies: [],
        /** Apply a broadcast body the way the server stores it. */
        apply(body) {
            const run = body && body.state && body.state.run ? body.state.run : null;
            srv.current = {
                songId: body.songId || null,
                componentIndex: (body.componentIndex === undefined) ? null : body.componentIndex,
                run: run ? {
                    position: run.position, total: run.total,
                    currentKind: run.current && run.current.kind === 'cue' ? 'cue' : 'song',
                    currentLabel: run.current && run.current.kind === 'cue' ? String(run.current.label || '') : '',
                } : null,
            };
        },
        /** The answer to service_code_current. */
        read() { return { ok: true, code: 'ABCD23', current: JSON.parse(JSON.stringify(srv.current)) }; },
    };
    return srv;
}
