import { createFileRoute, Link } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { BadgeCheck, Bell, ChevronLeft, ChevronRight, Crown, Gift, Handshake, Headphones, Menu, Plus, TrendingUp, UserRound } from "lucide-react";
import { Button } from "@/components/ui/button";
import hero from "@/assets/fruitgo-home-hero.webp.asset.json";
import apples from "@/assets/fruitgo-home-apples.webp.asset.json";
import bananas from "@/assets/fruitgo-home-bananas.webp.asset.json";
import oranges from "@/assets/fruitgo-home-oranges.webp.asset.json";
import growth from "@/assets/fruitgo-home-growth.webp.asset.json";
import { JoiningBonusBanner } from "@/components/pb/joining-bonus";
import { Logo, MobileShell, meta } from "@/components/pb/shell";
import { ApiError, api, apiConfigured, type ApiDashboard } from "@/lib/api";
import { inr, user } from "@/lib/demo-data";
import { usePreservedState } from "@/lib/navigation";

export const Route = createFileRoute("/")({ head: () => meta("Home", "Your Fruitgo balance, plans, rewards and team at a glance."), component: Home });
const fruits = [{ image: apples, name: "Fresh apples" }, { image: bananas, name: "Golden bananas" }, { image: oranges, name: "Fresh oranges" }];
const shortcuts = [{ label: "Our Plans", icon: Crown, to: "/plans" }, { label: "Gift Code", icon: Gift, to: "/gift-code" }, { label: "Our Team", icon: Handshake, to: "/team" }, { label: "Customer Support", icon: Headphones, to: "/support" }] as const;
function Home() {
  const real = apiConfigured();
  const q = useQuery({ queryKey: ["me-dashboard"], queryFn: () => api.get<ApiDashboard>("/me/dashboard"), enabled: real, retry: false, staleTime: 30_000 });
  const guest = real && q.isError && q.error instanceof ApiError && q.error.status === 401;
  const dash = real ? q.data : undefined;
  const [slide, setSlide] = usePreservedState("home-slide", 0);
  const displayName = real ? (dash?.user.name ?? (guest ? "Guest" : "Member")) : user.name;
  const avail = real ? (dash?.wallet.availableBalance ?? 0) : user.balance;
  const wdr = real ? (dash?.wallet.withdrawableBalance ?? 0) : user.earnings;
  const dep = real ? (dash?.wallet.depositBalance ?? 0) : user.balance;
  const showJoiningOffer = !real || guest || dash?.joiningBonusEligible === true;

  return <MobileShell className="pb-home-reference">
    <header className="fg-home-top"><Logo /><div className="flex gap-1">
      <Button asChild variant="ghost" size="icon" className="fg-header-icon" aria-label="Notifications"><Link to={guest ? "/login" : "/notifications"}><Bell />{(dash?.unreadNotifications ?? 0) > 0 && <span className="fg-notification-dot" />}</Link></Button>
      <Button asChild variant="ghost" size="icon" className="fg-header-icon" aria-label="Account menu"><Link to={guest ? "/login" : "/me"}><Menu /></Link></Button>
    </div></header>
    <main className="fg-home-content">
      <section className="fg-home-hero">
        <img src={hero.url} alt="Fresh fruit basket in an orchard with a woman holding an apple" fetchPriority="high" />
        <div className="fg-hero-copy"><h1>Fruit<span>go</span></h1><p>Grow Together…</p><div className="fg-hero-ribbon">Smart Earning<br />With Fruitgo</div><Button asChild size="sm" className="fg-hero-action"><Link to={guest ? "/login" : "/plans"}>Explore Plans <ChevronRight /></Link></Button></div>
      </section>
      <section className="fg-fruit-carousel" aria-label="Fruit collection">
        <div className="fg-fruit-grid">{fruits.map((_, i) => { const fruit = fruits[(i + slide) % fruits.length]; return fruit ? <img key={fruit.name} src={fruit.image.url} alt={fruit.name} /> : null; })}</div>
        <Button variant="outline" size="icon" className="fg-carousel-arrow fg-carousel-prev" aria-label="Previous fruits" onClick={() => setSlide(s => (s + 2) % 3)}><ChevronLeft /></Button>
        <Button variant="outline" size="icon" className="fg-carousel-arrow fg-carousel-next" aria-label="Next fruits" onClick={() => setSlide(s => (s + 1) % 3)}><ChevronRight /></Button>
        <div className="fg-carousel-dots">{fruits.map((f, i) => <Button key={f.name} variant="ghost" size="icon" aria-label={`Fruit slide ${i + 1}`} aria-pressed={slide === i} className={slide === i ? "is-selected" : ""} onClick={() => setSlide(i)} />)}</div>
      </section>
      <section className="fg-welcome" aria-label="Wallet overview">
        <div className="fg-welcome-main"><div className="fg-member-avatar"><Crown /><UserRound /></div><div className="fg-member-copy"><p>Welcome back,</p><h2>{displayName}<BadgeCheck /></h2><span>Keep Growing with Fruitgo…</span></div><div className="fg-available"><p>Available Balance</p><strong>{inr(avail)}</strong><TrendingUp /></div></div>
        <div className="fg-wallet-actions"><span>Deposits <b>{inr(dep)}</b></span><span>Earnings <b>{inr(wdr)}</b></span></div>
      </section>
      {showJoiningOffer && <JoiningBonusBanner to={guest ? "/login" : "/plans"} />}
      <nav className="fg-home-shortcuts" aria-label="Quick actions">{shortcuts.map(({ label, icon: Icon, to }) => <Button asChild variant="outline" key={to} className="fg-shortcut"><Link to={guest && to !== "/support" ? "/login" : to}><Icon /><span>{label}<ChevronRight /></span></Link></Button>)}</nav>
      <Link to={guest ? "/login" : "/plans"} className="fg-growth"><img src={growth.url} alt="Gold growth chart, coins and a growing seedling" /><div><h2>Fruit<span>go</span></h2><p>Better Opportunity<br /><em>Brighter Future…</em></p></div></Link>
      <div className="fg-fund-buttons"><Button asChild><Link to={guest ? "/login" : "/deposit"}><Plus />Add Funds</Link></Button><Button asChild variant="outline"><Link to={guest ? "/login" : "/withdraw"}>Withdraw<ChevronRight /></Link></Button></div>
    </main>
  </MobileShell>;
}
