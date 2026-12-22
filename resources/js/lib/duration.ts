type Translate = (key: string, replacements?: Record<string, string | number>) => string;

/**
 * A service length for people to read, the same on the website, the booking page and in the app: "45 min", "1 h", "1 h 30 min".
 * The same rule lives in app/Support/Duration.php: change both together.
 */
export function formatDuration(t: Translate, minutes: number): string {
    if (minutes < 60) {
        return t(':count min', { count: minutes });
    }

    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;

    return rest === 0 ? t(':hours h', { hours }) : t(':hours h :minutes min', { hours, minutes: rest });
}
