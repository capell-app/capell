/** Rounded up, so a file just over the limit never reads as the same size as it. */
export function megabytes(bytes) {
    return String(Math.max(Math.ceil(bytes / 100000) / 10, 0.1))
}
