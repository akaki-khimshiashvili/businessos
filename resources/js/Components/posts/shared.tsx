import { useId, useState } from "react";
import { cn } from "@/lib/cn";
import type { FeedAccount } from "./AccountFeed";

export function Avatar({
    account,
    picture,
    className,
}: {
    account: FeedAccount;
    picture: string | null;
    className?: string;
}) {
    const [failed, setFailed] = useState(false);

    if (picture && !failed) {
        return (
            <img
                src={picture}
                alt=""
                onError={() => setFailed(true)}
                className={cn(
                    "shrink-0 rounded-full bg-surface-2 object-cover",
                    account.provider === "instagram" &&
                        "ring-2 ring-[#e1306c] ring-offset-2 ring-offset-surface",
                    className,
                )}
            />
        );
    }

    return <BrandMark provider={account.provider} className={className} />;
}

/** Facebook's round "f" or Instagram's camera, drawn simply, so each account is recognisable at a glance. */
export function BrandMark({
    provider,
    className,
}: {
    provider: "instagram" | "facebook";
    className?: string;
}) {
    const gradient = useId();

    if (provider === "facebook") {
        return (
            <svg
                viewBox="0 0 24 24"
                className={cn("shrink-0", className)}
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="12" fill="#1877F2" />
                <path
                    fill="#fff"
                    d="M13.5 20v-6.2h2.1l.3-2.5h-2.4V9.8c0-.7.2-1.2 1.2-1.2H16V6.4c-.2 0-1-.1-1.9-.1-1.9 0-3.1 1.1-3.1 3.2v1.8H9v2.5h2V20z"
                />
            </svg>
        );
    }

    return (
        <svg
            viewBox="0 0 24 24"
            className={cn("shrink-0", className)}
            aria-hidden="true"
        >
            <defs>
                <linearGradient id={gradient} x1="0" y1="1" x2="1" y2="0">
                    <stop offset="0" stopColor="#FEDA75" />
                    <stop offset="0.35" stopColor="#FA7E1E" />
                    <stop offset="0.6" stopColor="#D62976" />
                    <stop offset="1" stopColor="#4F5BD5" />
                </linearGradient>
            </defs>
            <circle cx="12" cy="12" r="12" fill={`url(#${gradient})`} />
            <rect
                x="6.5"
                y="6.5"
                width="11"
                height="11"
                rx="3.2"
                fill="none"
                stroke="#fff"
                strokeWidth="1.6"
            />
            <circle
                cx="12"
                cy="12"
                r="2.6"
                fill="none"
                stroke="#fff"
                strokeWidth="1.6"
            />
            <circle cx="15.3" cy="8.7" r="0.8" fill="#fff" />
        </svg>
    );
}

/** "Just now", "5 min", "3 h", "2 d", then the date, like social apps show it. */
export function relativeTime(iso: string, locale: string): string {
    const date = new Date(iso);
    const seconds = (Date.now() - date.getTime()) / 1000;
    const relative = new Intl.RelativeTimeFormat(locale, {
        numeric: "auto",
        style: "short",
    });

    if (seconds < 60) {
        return relative.format(0, "second");
    }

    if (seconds < 3600) {
        return relative.format(-Math.floor(seconds / 60), "minute");
    }

    if (seconds < 86400) {
        return relative.format(-Math.floor(seconds / 3600), "hour");
    }

    if (seconds < 7 * 86400) {
        return relative.format(-Math.floor(seconds / 86400), "day");
    }

    return new Intl.DateTimeFormat(locale, {
        day: "numeric",
        month: "long",
        ...(date.getFullYear() !== new Date().getFullYear()
            ? { year: "numeric" }
            : {}),
    }).format(date);
}
