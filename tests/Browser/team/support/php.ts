import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import { phpEnv, ROOT, SEED_FILE } from './env';

export type BusinessKey = 'clinic' | 'shop' | 'responder' | 'appointments' | 'solo';

export interface Person {
    id: number;
    name: string;
    email: string;
}

export interface Business {
    shopId: number;
    owner: Person;
    staff: Person;
    /** The clinic only: a second operator and a doctor's login. */
    staff2?: Person;
    doctor?: Person;
}

export function seed(): Record<BusinessKey, Business> {
    return JSON.parse(fs.readFileSync(SEED_FILE, 'utf8'));
}

/** Runs a support script with the e2e environment and returns the JSON it printed after "@@". */
export function runPhp<T>(script: string, ...args: string[]): T {
    const output = execFileSync('php', [`tests/Browser/team/support/${script}`, ...args], { cwd: ROOT, env: phpEnv(), encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
    const marker = output.lastIndexOf('@@');

    if (marker === -1) {
        throw new Error(`${script} ${args[0] ?? ''} failed:\n${output}`);
    }

    return JSON.parse(output.slice(marker + 2)) as T;
}

export interface ChatRow {
    id: number;
    status: string;
    handler: string;
    claimedBy: number | null;
    claimedAt: string | null;
    messages: { text: string; fromShop: boolean; sentBy: string | null }[];
}

const e2e = <T>(command: string, data: Record<string, unknown>): T => runPhp<T>('e2e.php', command, JSON.stringify(data));

export const db = {
    /** A new open chat of the business, waiting for a person. withItem: a shop chat an order can be made from. */
    createChat: (business: BusinessKey, options: { buyer?: string; text?: string; withItem?: boolean } = {}): number =>
        e2e<{ id: number }>('chat:create', { shopId: seed()[business].shopId, ...options }).id,
    chat: (id: number): ChatRow => e2e<ChatRow>('chat:read', { id }),
    /** As if the claim was made this many hours ago. */
    ageClaim: (id: number, hours: number): void => void e2e('chat:age', { id, hours }),
    /** The buyer writes again, delivered the way a real webhook would. */
    buyerWrites: (id: number, text = 'კიდევ ერთი კითხვა მაქვს'): void => void e2e('chat:buyer', { id, text }),
    /** The AI assistant answers the buyer. */
    assistantWrites: (id: number, text: string): void => void e2e('chat:assistant', { id, text }),
    /** A published post with a photo on the business's demo account. */
    createPost: (business: BusinessKey, caption: string): number => e2e<{ id: number }>('post:create', { shopId: seed()[business].shopId, caption }).id,
    /** Someone new comments under a post made with createPost. */
    comment: (business: BusinessKey, postId: number, buyer: string, text: string): void => void e2e('post:comment', { shopId: seed()[business].shopId, postId, buyer, text }),
    /** An order placed in the business's Shopify store just now. */
    shopifyOrder: (business: BusinessKey, name: string, buyer: string): void => void e2e('order:shopify', { shopId: seed()[business].shopId, name, buyer }),
    /** Removes every chat of the business, for tests that count them. */
    clearChats: (business: BusinessKey): void => void e2e('chat:clear', { shopId: seed()[business].shopId }),
    /** Puts a staff member's access back to the defaults. */
    resetPermissions: (business: BusinessKey, userId: number): void => void e2e('member:reset', { shopId: seed()[business].shopId, userId }),
};
