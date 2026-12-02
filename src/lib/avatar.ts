import defaultAvatar from "@/assets/powerbank-avatar.webp.asset.json";

export const DEFAULT_AVATAR_URL = defaultAvatar.url;

/** Resolves the active user's avatar URL (real API or demo store) with default fallback. */
export function resolveAvatarSrc({
  real,
  apiAvatarUrl,
  demoAvatarUrl,
  failedSrc,
}: {
  real: boolean;
  apiAvatarUrl?: string | null;
  demoAvatarUrl?: string | null;
  failedSrc?: string | null;
}): { avatarSrc: string; rawAvatarSrc: string; customAvatarUrl: string } {
  const customAvatarUrl = real ? (apiAvatarUrl ?? "") : (demoAvatarUrl ?? "");
  const rawAvatarSrc = customAvatarUrl || DEFAULT_AVATAR_URL;
  const avatarSrc = failedSrc === rawAvatarSrc ? DEFAULT_AVATAR_URL : rawAvatarSrc;
  return { avatarSrc, rawAvatarSrc, customAvatarUrl };
}

