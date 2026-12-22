import { MessageCircle, Phone } from "lucide-react";
import { BRANDS, BrandIcon, type Brand } from "@/Components/icons/BrandIcon";
import { cn } from "@/lib/cn";

/**
 * Where someone wrote from, beside the channel's name: the network's own logo in the text color, a phone for a call and
 * a chat bubble for anything else. Decoration: the name next to it is what screen readers read.
 */
export function ChannelMark({ channel, className }: { channel: string; className?: string }) {
    const classes = cn("size-4 shrink-0 text-fg-2", className);

    if (channel in BRANDS) {
        return <BrandIcon brand={channel as Brand} mono role="presentation" aria-label={undefined} aria-hidden="true" className={classes} />;
    }

    const Icon = channel === "phone" ? Phone : MessageCircle;

    return <Icon className={classes} strokeWidth={2} aria-hidden="true" />;
}
