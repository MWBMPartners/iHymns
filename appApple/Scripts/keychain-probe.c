/*
 * keychain-probe.c
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 *
 * Run INSIDE the no-keychain sandbox before the tests. Exits 0 only if every
 * Keychain and trust service is refused and the keychain folder cannot be
 * opened. It looks service names up and sends them nothing.
 */
#include <dirent.h>
#include <errno.h>
#include <mach/mach.h>
#include <servers/bootstrap.h>
#include <stdio.h>
#include <stdlib.h>

int main(void) {
    const char *denied[] = {"com.apple.SecurityServer", "com.apple.securityd.xpc",
                            "com.apple.secd", "com.apple.security.agent", "com.apple.trustd.agent", "com.apple.trustd", 0};
    int problems = 0;
    for (int i = 0; denied[i]; i++) {
        mach_port_t port = 0;
        kern_return_t result = bootstrap_look_up(bootstrap_port, (char *)denied[i], &port);
        /* BOOTSTRAP_NOT_PRIVILEGED is what a sandbox refusal looks like. */
        if (result != BOOTSTRAP_NOT_PRIVILEGED) {
            fprintf(stderr, "probe: %s is not refused (%d)\n", denied[i], result);
            problems++;
        }
    }
    const char *home = getenv("HOME");
    char path[1024];
    if (!home || home[0] != '/') return 1;
    int length = snprintf(path, sizeof path, "%s/Library/Keychains", home);
    if (length < 0 || (size_t)length >= sizeof path) return 1;
    DIR *folder = opendir(path);
    if (folder) {
        fprintf(stderr, "probe: the keychain folder can be opened\n");
        closedir(folder);
        problems++;
    } else if (errno != EPERM) {
        /* A missing directory or ordinary file permissions prove nothing. */
        fprintf(stderr, "probe: no explicit sandbox refusal for the directory\n");
        problems++;
    }
    return problems ? 1 : 0;
}
