import { xsrfToken } from "@/lib/realtime";

/** A JSON request to the app; throws with the server's own explanation when it gave one. */
export async function send<T = unknown>(
    method: "GET" | "POST" | "PUT" | "PATCH" | "DELETE",
    url: string,
    body?: Record<string, unknown>,
): Promise<T> {
    const response = await fetch(url, {
        method,
        headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-Requested-With": "XMLHttpRequest",
            "X-XSRF-TOKEN": xsrfToken(),
        },
        body: body ? JSON.stringify(body) : undefined,
    });
    const data = await response.json().catch(() => null);

    if (!response.ok || data === null) {
        throw new Error(data?.message ?? "");
    }

    return data as T;
}
