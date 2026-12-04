/**
 * Private-channel authorization for Echo, sent the way Inertia sends its own requests: the session
 * cookie plus the XSRF token read from its cookie at the moment of the request.
 */
type AuthCallback = (error: Error | null, data: { auth: string; channel_data?: string } | null) => void;

export function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

export function authorizeChannel(channel: { name: string }) {
    return {
        authorize(socketId: string, callback: AuthCallback) {
            fetch('/broadcasting/auth', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({ socket_id: socketId, channel_name: channel.name }),
            })
                .then(async (response) => {
                    if (!response.ok) {
                        throw new Error(`Channel authorization failed (${response.status})`);
                    }

                    callback(null, await response.json());
                })
                .catch((error: Error) => callback(error, null));
        },
    };
}
