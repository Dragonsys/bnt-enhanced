# Player Guide

This guide covers how BlackNova Traders plays: your ship, travel, trade, planets, combat, the law, teams and the round
you are in. The numbers are the defaults. An admin can change many of them (Admin -> Settings), and a round's
[game mode](ROUNDS_AND_MODES.md) can change starting credits, turns and production.

- [Getting started](#getting-started)
- [Your ship](#your-ship)
- [Skills](#skills)
- [Missions](#missions)
- [Badges](#badges)
- [Getting around](#getting-around)
- [Trading](#trading)
- [The Intergalactic Bank](#the-intergalactic-bank)
- [The galaxy lottery](#the-galaxy-lottery)
- [Planets](#planets)
- [Combat](#combat)
- [The law: alignment, Wanted and bounties](#the-law-alignment-wanted-and-bounties)
- [Teams](#teams)
- [Messages, news and events](#messages-news-and-events)
- [Rankings and profiles](#rankings-and-profiles)
- [Rounds and winning](#rounds-and-winning)
- [Strategy tips](#strategy-tips)

## Getting started

Sign up on the front page with an email address, a password and a captain's name, and pick one of six ship types
(described below; a starbase can refit your ship as another type later). You start in **sector 1**, a Federation
starbase where nobody can attack you. New captains are also covered by **newbie protection** until they have played for
a while or grown past a quarter of a typical active player's score. You can give it up early on the Status page, and it
ends at once if you attack anyone or deploy sector defences.

The menu at the top of every page leads to everything below. On a server that uses the Deep Space style it is a grouped
sidebar that folds behind a **Menu** button on a phone. **Main** shows your sector: its port, planets, ships, links, the
round and anything happening near you. While you are docked at a port or landed on a planet, **Main** takes you back
there instead, and you press **Exit Port** or **Leave Planet** to return to the sector (moving away also undocks you).
**Status** shows your ship, cargo, devices and settings.

**API tokens.** If you use an app or script that plays through the game's API, give it a token instead of your password.
Open **Manage API tokens** on the Status page (`/settings/api-tokens`), name the token, copy it from the page (it is shown
only once) and put it in the app. The page lists each token's name, when it was made and when it was last used. You can
revoke one token or all of them at once, which signs that app out straight away. You can hold a limited number of tokens
at a time (10 by default).

**Signing in.** If you give the wrong password a few times in a row, the game stops accepting sign-ins for a while, and it says
"Too many failed logins. Please try again in a few minutes." The wait applies to your account and to your address, on the
website and in apps alike, and it also refuses the right password until it is over, so wait it out and try again. A
correct sign-in never counts against you.

**Changing your password.** **Change password** on the Status page (`/settings/password`) asks for your current password
and a new one (twice). Changing it signs out every app that uses one of your API tokens, so make a new token afterwards.
If the game administrator makes you change your password (after a leak, for example), the next page you open is this
one, and nothing else in the game opens until you have changed it, though **Sign out** still works. If you have forgotten
the current password, sign out and use **Forgot password** on the front page. Finishing that reset also ends the
requirement.

**Contact the admin.** If you want to report a bug or a player, or ask something this guide does not answer, use **Contact
the admin** on the Status page or the button at the top of this guide (`/contact-admin`). Choose what it is about (Bug,
Report a player, Question or Other), write a subject (up to 100 characters) and a message (up to 2,000), and send it. For
a report about a player, give the player's name and say what happened. The same page lists your earlier requests and shows
whether each is still waiting or has been answered. The admin's answer also arrives as an in-game message from the
Galactic Courier, and the admin closes the request once it is dealt with. To keep the admin's inbox usable you can send a
limited number of requests in any 24 hours (5 by default), and the page shows how many you have used. The admin can also
switch the page off.

Turns are the game's clock. Moving, long-range scans and fighting cost them, while trading at a port and the ordinary
scan do not. New turns arrive every two minutes up to a maximum you can bank, as long as you have signed in within the
last 30 days. Turns that arrive while the bank is full are lost, so the Main and Status pages warn you when it is nearly
full and say how long until it is. The **Turns-full reminder** on the Status page also sends you an inbox message when
it fills.

## Your ship

### Ship types

| | Scout | Merchant | Warship | Balanced | Phantom | Seeker |
|---|---|---|---|---|---|---|
| Cargo holds | 70% | 200% | 60% | 100% | 80% | 100% |
| Damage you deal when attacking | 80% | 60% | 150% | 100% | 70% | 80% |
| Damage you take when attacking | ÷0.7 | ÷0.8 | ÷1.4 | normal | ÷0.8 | ÷0.9 |
| Escape (speed) | 150% | 80% | 90% | 100% | 120% | 100% |
| Turn cost (warp and realspace) | 50% | 120% | 150% | 100% | 80% | 100% |
| Cloak / sensors | normal | normal | normal | normal | cloak +5 | sensors +5 |
| Starting credits / turns | 2,000 / 200 | 5,000 / 100 | 1,000 / 150 | 3,000 / 150 | 2,500 / 175 | 3,000 / 150 |
| Starting fighters / torpedoes | 10 / 0 | 10 / 0 | 5 / 10 | 10 / 0 | 10 / 0 | 10 / 0 |

**Level limits.** Each type has its own highest level per component (the Upgrades page shows "12 of 35"):

| | Scout | Merchant | Warship | Balanced | Phantom | Seeker |
|---|---|---|---|---|---|---|
| Hull | 35 | 50 | 45 | 45 | 35 | 40 |
| Engines | 50 | 45 | 45 | 45 | 50 | 45 |
| Power | 45 | 50 | 50 | 45 | 45 | 45 |
| Computer | 50 | 50 | 45 | 45 | 45 | 50 |
| Sensors | 50 | 45 | 45 | 45 | 50 | 50 |
| Beam weapons | 40 | 35 | 50 | 45 | 35 | 40 |
| Torpedo launchers | 40 | 35 | 50 | 45 | 35 | 40 |
| Shields | 40 | 45 | 50 | 45 | 40 | 40 |
| Armour | 35 | 45 | 50 | 45 | 35 | 40 |
| Cloak | 50 | 40 | 35 | 45 | 50 | 40 |

The server's admin may change these. If a limit is lowered below what your ship has, the shipyard sells the extra
levels back at the usual half refund and sends you a message saying what was sold. Energy, fighters, torpedoes and
armour points the lower levels cannot hold are removed too, and the message says so; cargo stays, but you cannot load
more until it fits.

A Phantom's cloak counts 5 levels higher wherever it is set against sensors, whether that is hiding from long-range
scans, slipping away from an attacker or dodging contraband scans. A Seeker's sensors count 5 levels higher against
cloaks, which lets it see cloaked ships on long-range scans and stops them from slipping away.

The other rows of the table work like this:

- **Cargo** is how much you can carry from ports, planets, trade routes and salvage. Holds grow with your hull level,
  and colonists and energy take up holds too.
- **Combat** multipliers (times your Combat skill) scale the damage your own attacks do to ships and planets. The defence
  figure divides the damage your ship takes back while attacking.
- **Escape** decides whether you get away when another ship attacks you: your engines times this figure are compared
  with the attacker's, and if yours is higher you escape. A cloak better than the attacker's sensors also lets you slip
  away.
- **Turn cost** scales warp jumps and realspace jumps (see below). Turns are whole numbers, so on a warp jump you pay
  whole turns and the part of a turn you paid but did not use is kept for your next jump. A Scout pays 1 turn for every
  2 jumps (1 turn, then a free jump), a Merchant 6 turns for every 5 jumps, a Phantom 4 turns for every 5, Balanced and
  Seeker 1 turn a jump, and a Warship 3 turns for every 2 (2 turns, then 1). You need enough turns for what the next
  jump charges, so a Warship with 1 turn left may be stuck. The navigation computer and trade routes show the turns a
  trip will really cost.

Starting credits and turns in the table are for a Standard round. Other modes set a Balanced ship's starting values and
scale the other types by the same ratio, capped at the round's maximum turns.

**Refit.** You can change your ship type later at any starbase. The **Refit: Change Ship Type** section of the Upgrades
page lists the other types with their holds and costs. A refit costs 100,000 credits plus 10,000 for every total ship
level (the sum of your component levels), at the starbase's alignment prices, and you can do it once every 24 hours (the
admin may change these). Your upgrades, cargo and devices stay, except levels above the new type's limits, which are
sold back at the half refund as part of the refit (the section shows what and for how much). The cargo must fit the new
type's holds, so a Merchant full of ore has to sell some before becoming a Warship. In the same way, the energy,
fighters, torpedoes and armour points must fit the levels left after the sell-back, or the refit is refused until you
use or sell some. Starting bonuses are not given again.

New players do well with Balanced or Merchant. Warships want a fight, and Scouts reward careful play.

### Upgrades

At a starbase (Upgrades in the menu) you can raise ten components: **hull** (cargo holds), **engines** (realspace speed
and escape), **power** (energy capacity), **computer**, **sensors** (long-range scan reach and seeing through cloaks),
**beams**, **torpedo launchers**, **shields**, **armour** and **cloak**. Each level costs 1.5 times the last (1,000
credits x 1.5^level, less your Engineering bonus). A level can be sold back for half its list price, as long as what that
component limits still fits the lower level. Hull limits cargo, power limits energy, the computer limits fighters,
torpedo launchers limit torpedoes and armour limits armour points, so sell, unload or use the extra first. Type a number
in the box next to **Upgrade** or **Downgrade** to buy or sell several levels at once (up to 100). Each costs the same as
buying it on its own, and the card shows how many you can afford. A component goes up to your ship type's limit for it
(see Level limits above; 50 at most).

If you are saving up for something big, enter the level in a card's **Save for level** box and press **Set target**. The
Upgrades and Main pages then show what it costs from your current level, how many credits you still need, and when you
can afford it. You can keep one target at a time, and it clears itself once you reach it.

The same starbase sells fighters and torpedoes (as many as your computer and torpedo launchers hold) and devices.

### Repairs

**Armour points.** Armour points do not come back by themselves in a fight or a trade. You buy them at a starbase, in the
**Repairs** section of the Upgrades page (the same page as the upgrades). A point costs 5 credits (the admin sets the
price; an Outlaw pays the usual starbase surcharge and a Paragon the discount), and your ship holds as many points as its
Armor level allows (100 at level 0, then 1.5 times as many for each level). Type how many points to buy; you cannot buy
more than fit. **Fill up** buys every point that still fits, or as many as your credits cover. Pirates are refused at
starbases, as for everything else.

**Damaged components.** A damaged component works at its level minus the damage (never below 0) until it is repaired,
while its upgrade level stays what you paid for. A damaged ship fights, and flees, at those lower levels. Beams, shields,
armour, sensors and cloak count at their working levels, and so do the engines in the escape check and in realspace
flight (a realspace jump takes more turns). The Status page shows each damaged component ("5 (damaged by 2, works at
3)"), and so does the API (`ship.component_damage`). Fights damage components only when the admin has turned on chance in
combat (see Combat), which is off by default.

At a starbase the Repairs section lists each damaged component with the price of repairing one level or all of its
damage. A damaged level costs 60% of what that upgrade level costs to buy (your Engineering bonus and the starbase's
alignment prices count as for upgrades), and the admin sets the percentage. Selling levels back trims the damage to the
levels that are left. The hull, power, computer and torpedo launchers can be damaged and repaired too, but what they
limit (cargo, energy, fighters, torpedoes) stays as their upgrade level allows.

**On your own planet.** Ships also repair slowly, for free, while they are in a sector with one of their own planets
(landed or not, and it does not matter which planet). Every 2 minutes the ship gets back half a percent of its armour
maximum (at least 1 point), and one level of each damaged component comes back for every 6 hours since it was last
damaged or repaired. The admin can change the rates or switch it off. NPC ships do not use it.

An escape pod or a free rebuild gives you a ship with no damage.

### Devices

Devices are bought at a starbase and used under **Devices** or automatically.

- **Escape pod**: if your ship is destroyed, a basic ship is rebuilt in sector 1 at your next login (other devices are
  lost with the ship). The pod is used up, every ship level goes back to 0, and you get a short respawn shield.
  Without a pod, a destroyed ship is gone, but you keep your login: you pick a new name and ship and
  [start over](#starting-over-after-a-lost-ship), unless it was small enough for the **free rebuild** below.
- **Emergency warp drive**: fires when you are attacked and throws you to a random sector.
- **Mine deflector**: absorbs a minefield hit (hull 8 or more).
- **Fuel scoop**: gathers energy into free holds on every jump (not on trade-route runs), and 1 energy per light-year
  in realspace.
- **Long-range ship detector**: shows on Scan and Devices the last other ship to enter your sector and each linked one.
- **Space beacon**: leaves a message in the current sector.
- **Warp editor**: creates or destroys a warp link (one way or both) between your sector and another. Neither end may
  be Federation space or a starbase, and a sector keeps at least one link out and has at most `game.max_links`.
- **Genesis torpedo**: creates a new, empty planet you own in the current sector. It does not work in sector 1 (in any
  game mode), in Federation space, at a starbase, once the sector holds `devices.max_planets_per_sector` planets, or
  where someone outside your team has sector defences.
- **Shielded cargo holds** (Smuggling rounds only): each hides 10 units of contraband.
- **Survey probe**: sold in every round (25,000 credits, up to 10 carried). You launch it from Devices at a sector you
  know, and it charts every sector within 3 jumps of it in full (ports, links, defences, as they are at that moment)
  from anywhere. A charted sector counts as seen from a distance, not as visited. The ports it finds are added to Known
  Ports (prices come from docking). In a [Blind Navigation round](#blind-navigation-rounds) it is how you reveal the
  map.

**Free rebuild for small ships.** A ship destroyed without an escape pod is not always the end. If the average of its ten
component levels (hull, engines, power, computer, sensors, beams, torpedo launchers, shields, armour, cloak) is 8 or
less, it is rebuilt for free at your next login, and you keep your account. You get the **same ship** back, with every
component at the level it had. It is repaired and reloaded as after an escape pod (100 fighters, 100 armour points, 1,000
energy, no torpedoes), but its cargo and all its devices are lost, and it starts again in sector 1. Your credits, bank
account and planets stay as they were. Unlike an escape pod it gives no respawn shield, and it works once every 7 days
for the same ship. If it is destroyed again sooner, you start over with a new captain instead, and the start-over page tells
you when the next free rebuild is possible. An escape pod always comes first when you have one. Sudden Death / Ironman
rounds have no free rebuild. An admin can change the limit and the wait (Admin -> Settings) or switch it off.

### Starting over after a lost ship

If your ship is destroyed and you have no escape pod, and it is not due a free rebuild, your captain is finished, but you
do not need a new account or a new email. Sign in as usual and the game takes you to a page that says your ship is gone. It
is the only page that opens (plus the news, the rankings and the help) until you choose a **new name** and a ship type and
press **Start over**. If you stay signed in when your ship is destroyed, the next page you open does the same.

You come out as a completely new player, with your login but nothing else. The new captain gets the starting credits and
turns, a ship of the type you chose with every part at level 0, no cargo, devices or skills, and sector 1, and has no team,
messages, contacts, missions, explored map or bank account. The new name has to be at least 3 characters and not used by
anyone, your old name included. The old captain stays as they were: they keep their name and their score in the Rankings with
the **Destroyed** tag, and nobody can sign in as them again. Their planets break away and declare independence, their
sector fighters and mines and trade routes are removed, bounties on them are cancelled (whoever placed one gets part of
the credits back), and their bank account is emptied. The free rebuild and respawn shield waiting times carry over to the
new captain, so starting over does not reset them. A banned account cannot start over. If you have an escape pod or a free
rebuild is due, you get that instead, as the same ship, and keep your planets and bank account. Sudden Death / Ironman
rounds have the Fallen Commander page instead. An app can do the same with `POST /api/v1/auth/start-over`.

### Self-destruct: starting over

If a game has gone properly wrong, with a loan you cannot repay, a Wanted status you cannot shake, or a ship that cannot go
anywhere useful, you do not have to make a new account. **Status -> Self-destruct** scuttles your ship and starts you over
on the same account. You type the name of your ship to confirm (your own name, if the ship has none; capital letters do not
matter), and it cannot be undone.

You come out with a brand-new ship of your type, exactly as a new captain starts: the starting credits and turns, every
part at level 0, no cargo, devices or skills, and sector 1. Your Intergalactic Bank account is emptied, so any loan
disappears with the balance. Your alignment, Wanted status and infamy start from a new captain's. Bounties on you are
cancelled and nobody collects them; whoever placed one gets part of the credits back, the same share as when a bounty runs
out. Every planet you own breaks away and declares independence, as when a planet is left alone for too long: it keeps most
of its defences, belongs to nobody, and anyone who beats its fighters can claim it. The fighters and mines you left in
sectors are removed, your trade routes are deleted, and the news prints a line about it. A new ship gets no respawn shield,
and the free rebuild counts as used, so being destroyed soon afterwards ends the ship as it normally would.

You keep your account, name, team, messages, contacts, mission progress, the map you have explored and your Hall of Fame
records.

It is not always open. You cannot self-destruct within 24 hours of a fight, whether you attacked or were attacked, and
after you do it you wait 7 days before the same account can do it again. It is not available in Sudden Death / Ironman
rounds, where being knocked out has its own way back. The page tells you what is stopping you and for how long. An admin
can change the two waits (Admin -> Settings) or switch it off.

## Skills

Playing earns **skill points** into one pool, which you spend on any skill on the **Skills** page. Here is what earns
them:

| You | Points |
|-----|--------|
| make a single trade worth 50,000 credits or more | 1 per 50,000 credits of that trade |
| destroy another ship | 3 |
| capture a planet | 3 |
| raise a ship component to a level that is a multiple of 5 | 1 |
| visit 100 different sectors (every further 100 earns another) | 1 |

| Skill (0-100) | Bonus per level | At 100 |
|---------------|-----------------|--------|
| **Trading** | 0.5% better port prices (you buy cheaper and sell dearer) | 50% |
| **Combat** | 1% more damage when you attack | double damage |
| **Engineering** | 0.4% off ship upgrades | 40% off |
| **Leadership** | 0.25% better port prices for your teammates in the same sector | 25% |

A sector counts the first time your ship is there. Coming back to it earns nothing, and a sector you only saw on a
long-range scan counts once you actually go there. Sectors your ship has already visited count from the start.

Raising a skill from level N costs 1 + N/10 points (rounded down), so levels 0-9 cost 1 point each, 10-19 cost 2, and
so on, and 550 points take one skill from 0 to 100. Combat stacks with your ship type: a Warship with Combat 100 deals
1.5 x 2 = 3 times normal damage when it attacks.

Leadership helps your team, not you. When you trade at a port, the highest Leadership among your teammates in that
sector is added to your own Trading bonus, and the two together never improve prices by more than 50%. A ship with no
team gets nothing from Leadership.

Destroying a ship always earns 3 points, whoever it was.

## Missions

The **Missions** page (in the menu) lists long-term goals that pay credits once. Each mission has three tiers with a
progress bar. When you reach the goal of the open tier, a **Claim** button appears and pays the reward, and the next tier
opens once you have claimed the one before it. Your progress is a running total, so if you were already past the next
goal you can claim it straight away, one tier at a time. A reward is paid only once, and missions start over with every
new round (credits you were paid stay yours).

| Mission | Counts | Default tier goals | Default reward (first tier; the second pays 3 times it, the third 10 times) |
|---------|--------|------------|------|
| **Trader** | port trades worth at least 1,000 credits each | 50 / 250 / 1,000 | 20,000 |
| **Merchant** | credits moved through ports, buying and selling | 1 million / 10 million / 100 million | 50,000 |
| **Explorer** | sectors you have been in this round (once each; a sector only scanned or surveyed counts when you go there) | 50 / 200 / 500 | 25,000 |
| **Builder** | bases finished on your planets | 1 / 3 / 10 | 250,000 |
| **Bounty Hunter** | destroyed ships that paid you a bounty | 1 / 5 / 20 | 100,000 |
| **Warrior** | ships you destroyed in combat | 1 / 10 / 50 | 50,000 |

These are the defaults. The admin can switch single missions off (they then disappear from the page), change any goal,
reward, name or text, and set how much a trade has to move to count for the Trader mission (1,000 credits by default).
The page always shows the goals and rewards this server uses. If the admin lowers a goal you can claim that tier at once,
and raising a goal never takes back a tier you have already claimed. The admin can also switch missions off for the whole
server, and the page then says so. Computer players (NPCs) take no part. Progress is counted from the moment the server
has the database update for missions, and it keeps counting while missions are switched off. The same list and claiming
are in the API (`GET /api/v1/game/missions`).

## Badges

Badges are small awards that sit on your profile. They are for show: they pay no credits, give no skill points and change
nothing about how your ship plays, so there is nothing to farm. Each one is saved the moment you earn it, and you keep it for
good. A new universe does not take them away, and a ship that was destroyed keeps the badges it earned, though a captain who
starts over after losing their ship begins again with none. Computer players (NPCs) do not earn badges.

Five badges have tiers. Each tier is a ring around the badge, **Bronze**, **Silver**, **Gold** and **Platinum**, and they use
the same levels as the milestone news, so reaching a level that makes the news also earns you the next tier. The game checks
those levels every half hour, so a new tier can take a little while to show. The one-time badges below are saved the moment they happen.

| Badge | Counts | Default tiers (Bronze / Silver / Gold / Platinum) |
|-------|--------|------------|
| **Trader** | credits traded | 1 million / 10 million / 100 million / 1 billion |
| **Commander** | your score | 2,500 / 10,000 / 25,000 / 100,000 |
| **Colonist** | planets you own | 1 / 5 / 10 / 25 |
| **Warrior** | ships you destroyed in combat | 1 / 10 / 50 / 100 |
| **Veteran** | turns used | 1,000 / 10,000 / 100,000 (Bronze, Silver, Gold) |

The other five are earned once:

| Badge | How to earn it |
|-------|----------------|
| **Explorer** | Visit 100 different sectors. A sector counts once however often you return, and one you only scanned or surveyed counts when you go there. |
| **Bounty Hunter** | Collect a bounty by destroying a ship that carried one. |
| **Raid Survivor** | Survive an attack on your ship by a Xenobe raider (a pirate NPC). Getting away, outlasting it or winning all count, but not being destroyed. An attack by another captain or by the police does not. |
| **Lottery Winner** | Win a draw of the [galaxy lottery](#the-galaxy-lottery). |
| **Team Founder** | Found a team. Joining one does not count. |

Your own profile shows the whole badge case, with the badges you have earned lit and the others dimmed, and what each one asks
for. Another captain's profile shows only the badges they have earned, with the tier and the date. The admin can change the
milestone levels, and the tiers follow them, and a server can hide badges altogether. Badges are also in the API, on
`GET /api/v1/game/player/:id`. Badges you had already earned before the server added them are picked up the first time the
server shows badges after adding them, and show the date you really reached them where the game still has a record of it.

## Getting around

**Warp.** Each sector links to a few others, and a jump along a link costs 1 turn, scaled by your ship type (see Ship
types). Entering a sector can trigger its **sector defences** (mines and fighters someone has deployed there) and, in
Federation space, an inspection.

**Navigation computer.** Enter a sector under "Plot a course" on the main page, or pick one on the galaxy map, and it
shows the shortest warp route (up to 20 jumps), every stop and the turns it costs. "Engage autopilot" flies it, and drops
out of warp early if mines or sector fighters hit you, a hostile ship waits on the way or your turns run out.

**Hazard summary.** Before you jump, a short "Known hazards" banner reminds you what you already know about the sector
ahead: mines and sector fighters that are not yours or your team's (how many, and whose), a dead end, a one-way exit (you
can enter but not leave the way you came), and Federation space or the round's contested sector. It shows on Main for the
sectors linked from yours (only those with something to warn about) and on the navigation computer for the whole course.
It holds only what *you* have seen, from a visit, a scan of your own sector or a long-range scan, and every note says
how old it is ("As of 3h ago"). Defences laid since then are not in it, and a sector you have never seen shows nothing.
A long-range scan only tells you that defences are there, not what or whose, and a sector's exits are known once you
have been there. You can hide the banner with the **Hazard summary** switch on the Status page.

**Realspace.** Every sector has a place in space, measured in light-years from sector 1 at the centre. You can jump
straight to any sector, linked or not. The cost is the distance divided by your speed (every engine level is 20%
faster), rounded up, times your ship type's turn cost, and never less than 1 turn. Close by, warp is usually cheaper,
but across the galaxy, with good engines, realspace wins. Mines, fighters and inspections wait at the other end as
usual.

**Galaxy map** (`/galaxy`). It shows every sector and warp link at its real position, and you can pan, zoom and plot
courses on it.

**Scanning.** **Scan** shows ships and what is in your sector. A **long-range scan** costs 1 turn and lists every sector
within 2 jumps (one more per 10 sensor levels, up to 4) with its port, planets, ships and whether defences are
deployed. Ships whose cloak beats your sensors do not show up.

**Sector 1 towing.** Every few minutes the Federation tows large ships (hull over 5, or the level your server sets) out
of sector 1 to a neighbouring sector. Some servers add a second rule: a ship whose **score** is above a limit the admin
sets is towed too, even with a small hull. The score is the one on the Rankings page, and it counts your planets, your
bank balance and your credits as well as the ship, so a rich captain can pass the limit without building a big hull. The
Starbase Sector notice on the main page states the hull level and, when the score rule is on, the score limit, so you can
compare your own score on **Rankings** with it. A message from the Galactic Courier in your inbox says where your ship
went and which rule it broke. The tugs do not cut you off while you are shopping: a ship that is docked at the starbase
(you opened its port page and have not pressed **Exit Port**, or moved on) is left alone for up to 15 minutes, or the time
your server sets, and is towed on the first run after you leave or after that time is up. Sector 1 never holds a planet,
and in Citadel Control rounds nobody is towed.

## Trading

**Ports.** Each port sells its own product and buys the other three:

| Port | Sells | Buys |
|------|-------|------|
| Ore | ore | organics, goods, energy |
| Organics | organics | ore, goods, energy |
| Goods | goods | ore, organics, energy |
| Energy | energy | ore, organics, goods |

The port page's trading table is read from your side. A line above it names the port and what it sells and buys (for
example "Energy port: selling energy; buying ore, organics and goods."). Each commodity's **Port Status** is
**Selling** (you can buy it here, and the price reads "costs N cr each") or **Buying** (you can sell it here, and the
price reads "pays N cr each"). **Port stock** is what the port holds, **In your holds** is what you carry, and the
**Trade** column has the Buy or Sell form. A Sell form appears only for something you carry, and otherwise the row says
you have none to sell. Buying here costs more when the port's stock is low, and selling here pays less when its stock is
high.

Prices follow the port's stock. A well-stocked product is cheap, and a product the port is short of pays well. Ports
restock over time. On the Concentric Rings map, sector 1 is a **Super-Port** that sells all four commodities, is always
full, and buys nothing. Your Trading skill improves every price.

**Sell all and refill.** The port page's **Sell All and Refill** box does a whole stop in one click. It sells everything
the port buys and fills your empty holds with what it sells, as much as your holds, the port's stock and your credits
allow. It shows the sales, the purchase and the profit first, and it happens all at once or not at all. If something
changes before you confirm (another captain trades there, say), it is refused and shows the new numbers. Under **What to
keep** you set how much of each commodity to leave aboard, and by default all your energy is kept, since you may want it
later for your planets or as fuel in a Fuel-Starved round. Colonists are never sold. At a Super-Port, you pick what to refill with.

**Scarcity rounds.** With the Scarcity modifier, ports restock more slowly, and each port can trade only so many units
this round, counting what you buy and what you sell together. The port page shows how much it has left, and a port at
its limit trades nothing more until the next round. Ports in Federation space have the smallest limits and ports in the
War Zone the largest.

**Wreck Fields rounds.** With the Wreck Fields modifier, every destroyed ship leaves a wreck where it died, holding a
share of its cargo plus a share of what its upgrades and devices cost, paid as credits. The ship that destroyed it has
the first claim for a while, and after that anyone in the sector can scoop it from the Salvage list on the main page for
one turn. Credits always fit, cargo fits as far as your free holds allow, and what doesn't fit stays for the next ship.
Losing your ship doesn't cost you your credits in these rounds, only the cargo you carried.

**Dump cargo.** On the Ship Status page, the Dump cargo form throws ore, organics, goods, energy or colonists out of
your holds. Enter an amount for each (a whole number, no more than you carry) and confirm. It costs 1 turn (the admin can
change that) and is not allowed in Federation space. What you dump does not vanish. It drifts in the sector as debris,
listed under Salvage on the main page, and any ship there can scoop it for one turn, as with a wreck (cargo as far as
free holds allow, and the rest stays). Debris lasts as long as a wreck does (48 hours unless the round says otherwise),
and later dumps in the same sector join the same pile. Dumped colonists can be scooped up again like any cargo, but
spacing people costs a little alignment (10 points by default, and only when Alignment & Bounties is on). You can use it
to make room in the holds, to drop cargo before a customs scan or a fight, or to leave supplies for a friend.

**Fuel-Starved rounds.** With the Fuel-Starved modifier, every warp jump burns energy from your hold (10 by default),
and a realspace jump burns that much for every turn it costs. Buy energy at ports that sell it before a long trip. If you
run short you are never stuck, because your ship drifts and the jump costs three times the turns. Fuel scoops gather
nothing in these rounds. Main, Port and Devices remind you of the rule.

### Blind Navigation rounds

With the Blind Navigation modifier you chart the galaxy yourself. The Round page lists the rule, and Main, the galaxy
map, the Navigation Computer, the long-range scan and Devices remind you of it.

The galaxy map shows only what you have charted. Your own sector, sectors you have visited and sectors a survey probe
revealed show normally. A sector seen only by a long-range scan is marked "Seen by long-range scan only" with the number
of links leaving it, and any other sector is a dim, unnamed dot with no port, starbase or links, which a search calls
uncharted. Links are drawn only out of sectors you have charted.

The long-range scan reaches one jump less than usual (never less than 1) and shows no port, starbase or Federation space
for sectors you have not charted. Visiting a sector, or surveying it, charts it.

The Navigation Computer and autopilot plot courses only along warp links you know, which means the exits of your own
sector and of every sector you have charted. If you know no route, they say so, and you can explore towards the sector or
launch a survey probe. A route may end at a sector you have not explored (shown as "Unexplored") but never passes
through one. You can always warp along a link out of your own sector, and a realspace jump by sector number always
works.

Survey probes (see [Devices](#devices)) are the quick way to chart an area. Pick your own sector or any sector you have
visited, scanned or surveyed.

NPC ships are not affected, and the API shows your ship the same things the pages do.

**Colonists, fighters and torpedoes.** Any port or starbase loads colonists into your holds (for your planets) and
unloads them, and starbases sell fighters and torpedoes.

**Starbases** are ports in protected sectors that also sell upgrades and devices. Prices depend on your alignment.
Paragons pay 5% less (the server may set more, never above 15%), Outlaws pay 15% more, and Pirates are turned away.

**Rumours.** When the server has rumours on, you can listen to tavern talk at a port (1 turn and 1,000 credits) or pay an
informant (1 turn and 10,000 credits, with prices varying by zone) for a tip about the galaxy, up to 3 a port each day.
Tips are true, stale or false by design.

**Contraband.** In Smuggling rounds, black markets buy and sell Void Relics for big profits, at the risk of customs;
see [Smuggling](ROUNDS_AND_MODES.md#smuggling).

**Known ports** (Ports in the menu). Your ship remembers the prices and stock it saw at each port the last time it
docked there or traded, and shows how old they are ("14m ago"). Other captains trade too, so old prices may have
changed. Ports you have only seen from a distance (a scan, or passing through) show "never docked" until you dock.
Prices older than a day (the admin may change this) are greyed out. The long-range scan, the galaxy map and the trade
routes page show the same ages, and the port in your own sector is always live. Each commodity says what the port does,
in the same words as the port page: **Selling** (you can buy it, at "costs N cr each") or **Buying** (you can sell it, at
"pays N cr each"), with the port's stock under a Selling price.

Click a column heading to sort the table by it, and click again to reverse it; an arrow beside the heading shows the column
and the direction. Ages sort by how old they are, and a price sorts by the price shown (in a commodity column the ports that
sell come first, cheapest first, and the ports that buy follow, so the best payers head the list when you sort downwards).
Ports with no price for that commodity always end up last.

**Trade routes** (Routes in the menu). You can save up to 10 routes between two ports that sell different products, and
run one up to 10 times per click. Each run buys this port's product, flies to the other port and sells it, and the next
run carries the other product back. Runs stop for sector defences, hostile ships, too few turns, or a load that would
not make a profit.

One end of a route can be one of your planets. From the planet, a run loads the ore, organics, goods and energy the port
buys (best price first) and sells them. The way back is empty or, with "supply the planet", carries the port's product to
unload there. A teammate's planet works too once its owner shares it ("Share with your team" on the planet's page).
Sharing stops when the owner unshares it, when either of you leaves the team, or when the planet changes hands, and a
route through it then stops with "planet lost". Routes can travel by warp or by realspace.

**Best routes from the prices you saw.** Below your routes, the page ranks loops between two ports by credits per turn
for one round trip with your holds. It uses the prices your ship saved when it docked or traded there (shown with their
age, so they may have changed since). Only ports you visited count, because ports seen from a distance have no prices.
Prices older than a day (the game's setting) are left out, and only your 60 most recently priced ports are compared, so
dock at more ports to find better loops. **Create route** saves a loop as a route. Some games switch the ranking off, and
it is always off in Sudden Death / Ironman rounds.

## The Intergalactic Bank

**IGB** in the menu. You can deposit credits for safe keeping (they earn interest and cannot be lost with your ship,
though a Sudden Death restart empties the account), withdraw them, transfer them to another player (5% fee, paid by the
sender, within the limits below) and take loans (a 10% fee kept back, interest added every two minutes). Your total debt
may not exceed 25% of your net worth, which counts as at least 10,000 credits, so anyone can borrow 2,500.

**Transfer limits.** To stop a new account from feeding credits to a main account, the bank limits transfers to other
players. A server can change or switch off each of these, and the IGB page lists the ones in force:

- your account must have used at least 100 turns before it can send credits (the receiver needs none);
- one transfer may be at most 50% of your net worth (your score squared, plus your bank balance, less any loan, counting
  at least the credits on your ship);
- you wait 5 minutes between transfers, and 30 minutes between transfers to the same player.

The same limits apply to **paying into your team's treasury** (the team is the receiver for the 30-minute wait), and bank
transfers and treasury deposits count together for the waits. Taking credits out of the treasury is not limited this
way. A refused transfer or deposit tells you which limit stopped it and how long to wait.

**Planet credits.** The bottom of the IGB page moves credits between your own planets, which is the only way to shift
them without flying there (nothing goes to or from your bank account). Both planets need a base. **Move** takes an
amount from one planet to another. **Sweep** gathers credits from all your other planets that have a base into one you
pick, optionally only from planets holding at least a minimum and taking at most a maximum from each. Planets without a
base are skipped, and the result tells you how many. The bank keeps 5% of the credits moved (rounded up to a whole
credit; the target planet gets the rest), and a move costs 1 turn, while a sweep costs 1 turn for every ten planets it
takes from. The same also works from the API. An admin can set a daily limit on the credits one ship may move this way.
The page shows what is left of it, a move over the limit is refused, and a sweep takes only what is left. Newbie
protection's transfer cap does not apply, because the credits stay with you.

## The galaxy lottery

The **Lottery** page (in the menu, next to IGB) is a small gamble on the side. There are two draws, each with a pot of its
own: a weekly one every Monday at midnight, and a bigger **mega** draw at midnight on the 1st of each month. Both use the
server's clock, and the page shows how long you have to wait for each.

A ticket costs a share of your score, 1% for a weekly ticket and never less than 1,000 credits, so a richer captain pays
more. A mega ticket costs five times the weekly price. The page shows the exact prices for you, and the price follows your
score at the moment you buy. You can hold up to 10 weekly tickets and 5 mega tickets in a draw, and you buy them with the
credits on your ship.

Three quarters of what you pay goes into that draw's pot, and the rest is gone for good. When the draw falls due, sometimes nobody wins,
and then the whole pot is kept for the next
draw of the same kind, so it keeps growing. Otherwise one sold ticket is picked at random, every ticket having the same
chance, and its captain gets the entire pot in credits on the spot. A week where nobody bought a ticket simply passes the
pot on as well. Tickets are for one draw only; they do not carry over. Every win makes the news, and the page lists the
latest winners.

Only players can buy tickets, computer players (NPCs) cannot. There is no lottery in a Sudden Death / Ironman round, the menu
link and page are not there, and the admin can switch it off for the server. The same page is in the API
(`GET /api/v1/game/lottery` and `POST /api/v1/game/lottery/buy`).

## Planets

**Claiming one.** Carry at least 100 colonists (loaded at any port) to an unowned planet and **Colonize** it, or
create your own with a genesis torpedo. **Planets** in the menu lists yours.

**NPC-held planets.** A new game starts with some planets already owned by the NPC factions (by default about one planet
in ten, and a server can change that). Federation planets lie in and near Federation space. Xenobe planets are in the War
Zone and out at the far edge of the map (in a Xenobe Swarm round, beside the hives), Merchant Guild planets are at ports
linked to other ports, and Free Captain planets are in the Free Trade Zone and at ports. They start well defended, with
Xenobe planets holding the most fighters and torpedoes and Guild and Free Captain planets the most credits, and they
appear on the planet pictures of their faction. Nobody sits on them to defend them, so you attack them like another
player's planet (scan first to see their defences) and can capture one. The usual law applies, and fighting in
Federation space can make you Wanted.

The NPC factions also gain planets as the game goes on. Now and then a Merchant Guild or Free Captain trader settles a
free planet it comes across, never in Federation space or at a starbase, and the news carries a short "Planet settled"
wire report with the holder's name and the planet's. A settled planet is lightly defended compared with the starting
ones, and it belongs to the faction's holder rather than to the trader, so destroying the trader does not free it. You
can attack it like any other NPC planet. No faction can hold more than a fixed share of the galaxy's planets (15% by
default). On a server where the admin allows it, Xenobe raiders also go after players' planets outside Xenobe Swarm
rounds, one attack at a time, picking planets they outgun. A planet they capture shows up in the news as "Planet
captured" like any other, and you can take it back from the Xenobe the same way.

**Scanning another player's planet.** A planet that belongs to someone else shows only its name, its owner and whether it
has a base. Its colonists, credits, fighters, torpedoes, ore, organics, goods, energy and production split show as ???
until you scan it. Be in its sector, open the planet's page and press **Scan planet (1 turn)** (a server can change the
cost). Every value is a separate roll, with a chance of (10 + your sensors - the owner's cloak / 2) x 5 percent, never
below 5 or above 95. Good sensors help and a cloaked owner hides more (a Seeker's sensors and a Phantom's cloak count 5
levels higher). A value that is missed stays ???, and you can scan again, for another turn, to try for the rest. The
result is saved with its age ("Last scan: 12m ago") and is not updated until you scan again, so it can be out of date.
The owner gets a message that you scanned the planet, with your name. Your own planets, your team's planets and unowned
planets show everything with no scan. The **Combat** page lists a planet's fighters from your last scan (??? if no scan found them) and links to the planet's page to scan it first.

**Production.** On the planet's management page, split its colonists between ore, organics, goods, energy, fighters and
torpedoes (as percentages). Planets also collect tax and interest credits, eat organics, and grow, or starve without
food. From the same page you can move ore, organics, goods, energy, colonists, fighters and credits between your ship and
the planet (cargo needs free holds, and fighters need room under your computer's limit).

**Bases.** For 10 million credits plus 10,000 each of ore, organics and goods from the planet, you can build a **base**.
It raises the planet's credit limit (from 10 million to 100 billion) and its defences (500 beams instead of 100, and much
heavier return fire), and an attacker must knock it out before the planet can be captured.

**Sharing.** "Share with your team" lets teammates use the planet as a trade-route end, and lists it under Team Planets on
your teammates' Planets page.

**Selling from a planet.** On a planet's Manage page, the **Market** box turns it into a shop. Tick **Market open** and give
each good you want to sell a price per unit; leave a price blank (or 0) and that good stays off the shelf. The **reserve** is
an amount you keep back: the planet never sells below it, so you can always count on that much for production or a base. The
prices start at what a port charges for the good, and you can ask up to 1,000 credits a unit (a server can change that). You
also choose who may buy, everyone or your team only, and whether to turn away ships that have a bounty on them.

Once the market is open, any ship in the planet's sector sees a **Market** section on the planet's page with the prices and
how much is for sale, and can buy there. Buying costs no turns. A buyer can take no more than the planet has above its
reserve, no more than their free cargo holds will carry, and no more than their credits pay for. What they pay goes into
the planet, and the Courier messages you about each sale ("Kestrel bought 200 ore at your planet Nova for 4,000
credits."), folding quick repeats into one message. You cannot buy from your own planet. A market closes, and forgets its
prices, if the planet changes hands, for example when it is captured. Over the API, `GET /api/v1/game/planet/:id` lists
the market, `POST /api/v1/game/planet/:id/buy` buys from it and `POST /api/v1/game/planet/:id/market` sets your own.

**Keeping your planets.** A planet nobody tends may break away. Once it has gone 14 days untended (30 days if it has a
base, and a server can change both), it can declare independence on any day. It rolls the dice once a day, with a 20%
chance by default, until you tend it again. You tend a planet by landing on it, opening its **Manage** page, moving
cargo, colonists, fighters or credits to or from it, changing its production, building on it, sharing it, or colonising
or capturing it. A ship of yours that stays landed on it keeps it tended too, and tending starts the clock over.

The Galactic Courier warns you by message when unrest is growing, 5 days before the earliest day (a server can change
that), and again, as "restless", 1 day before. Each message names the planet, its sector and the date from which it may
break away. No more messages follow each day after that, so keep an eye on your planets. NPC planets never break away,
and newbie protection does not stop it. A planet that breaks away belongs to nobody (the sector list calls it
**Independent**), makes nothing, and keeps 75-100% of its fighters and torpedoes and its base. The news reports it
("Colony of ... breaks away"). Defeat its fighters and anyone, you included, can colonise or capture it again.

**Getting there.** In the **Planets** table, each planet's sector has a **Plot course** button next to it that opens the
course plotter for that sector, with the route and its turn cost. A planet in your current sector shows "(here)"
instead.

**Planet Triage.** The **Planets** page lists all your planets in one table you can sort by any column. Checks along the
top show only the planets needing attention: **idle production** (part of the production mix goes to a store that is
already full, so it is wasted), **storage nearly full** (95% or more, with credits counted against the credit limit),
**starving** colonists, **no fighters or torpedoes**, **no base**, and **attacked** in the last 24 hours.

## Combat

**Ships** (Combat in the menu). You can attack another ship in your sector for 1 turn. Beams, torpedoes and fighters all
count, shields absorb damage and armour takes the rest. The ship is destroyed when the damage that gets past its shields
uses up its remaining armour points (or breaks through what its armour level can stop). The target may escape (see
above) or fire an emergency warp drive. Destroying a ship pays its bounty to a lawful killer and, in Ironman and Wreck
Fields rounds, leaves salvage.

**Chance in combat.** The admin can turn on a set of rolls for ship fights. It is off by default, and then every fight is
fixed, so the same ships always give the same result. With it on, your shots can miss. The hit chance is 85%, plus 5% for
each level of your beams, minus 5% for each level of the target's engines (never under 10% or over 95%), and a hit does
90% to 110% of its damage. The return fire rolls to hit in the same way. A hit that gets through the shields and does not
destroy the ship has a 30% chance to knock 1 or 2 levels off one of the target's components (beams, shields, armour,
engines, cloak or sensors) until it is repaired (see Repairs), and your own ship can be hurt by the return fire in the
same way. The ship you fire at has a 5% chance that a return hit that lands is a lucky one and does double damage.

Getting away is a roll too, not a fixed check. Its chance is 30% plus 10% for each level your engines are ahead of the
attacker's engines, or your cloak is ahead of the attacker's sensors (the better of the two), never under 5% or over 95%,
and a ship that gets away has a 20% chance to lose a level of its engines, shields or armour. The fight report tells you
when a roll mattered, whether it was a miss, a lucky hit, damaged components or the escape roll. The admin can replay any
such fight from its stored seed, and it comes out the same every time. The admin can change every number or switch single
rolls off.

**Planets.** Attacking a planet costs 5 turns. A planet with a base must lose its base first, while a planet without one
is captured when its defences fall. An attack that does not beat the defences ("defenses hold") leaves the base
standing. A planet's beams and fighters hit back.

**Fighter bombing (SOFA).** On the Combat page, "Bomb" launches some or all of your fighters at a planet in your sector
for 1 turn. The planet's beams shoot down up to 100 of them (500 with a base), each costing the planet one energy, and
the rest destroy the planet's fighters one for one, with any left over coming home. It never captures the planet,
damages its base or harms your ship. It simply softens a planet before a real attack.

**Sector defences** (Defenses in the menu). Deploy mines and fighters in a sector to hit anyone who enters. Sector
defences fight each other too, and you can see and retrieve your deployments from the same page.

**Where you can fight.** Never at starbases (except the contested sector of a Citadel Control round), and never against
teammates, captains under newbie protection or ships landed on a planet. In Federation space only Outlaws and Pirates can
be attacked (Federation Police may attack Wanted ships), and a captain who is not law-abiding becomes Wanted for it.
With the alignment rules off, Federation space protects nobody. Attacks shift your alignment.

**Attack logs** (Logs in the menu) list every attack you made and received, with the outcome (success, failure,
destroyed or escaped), damage, sector and time, and totals. The Recent Activity table sorts when you click a column heading, and on Attacks Made and Attacks Received the headings sort the whole list, not just the page you are on; Previous and Next keep the order you picked. You also get a message from the Galactic Courier when someone
attacks you, so you do not have to look there to find out (see Messages, news and events).

## The law: alignment, Wanted and bounties

Every captain has an **alignment** from Paragon to Pirate (the Alignment page). It moves with what you do. Attacking the
innocent or smuggling lowers it, and hunting outlaws raises it. It decides how far Federation space protects you, what
starbases charge you, and whether Federation Police NPCs hunt you. Breaking the law in Federation space makes you
**Wanted**, and paying the fine at a starbase clears it. The full rules are in
[ALIGNMENT_AND_NPCS.md](ALIGNMENT_AND_NPCS.md).

**Bounties** (`/bounties`, for signed-in players). The board lists every captain with an open bounty, the Federation's
and players' shares, who placed them, and where a Wanted captain was last seen (within 48 hours). You can place a bounty
there or from a profile, paid from your IGB balance, for at least 10,000 credits. "Anonymous" hides your name from
everyone for a 10% fee. The captain it is placed on gets a message with the amount and, unless it is anonymous, your name. Click a heading on the board or in your own bounties to sort it.
Player bounties expire after 30 days with half paid back, while Federation bounties last as long
as the target is Wanted. The killer collects them if they are lawful.

## Teams

Use **Teams** in the menu to create a team or accept an invitation. Members share team chat, a team page and a
**treasury**. Anyone pays in from their ship, the founder withdraws freely and sets a daily withdrawal limit for the
others (0 = founder only), and every movement is logged. Any member can invite captains, while the founder edits the
team, kicks members and can disband it (the treasury goes to the founder). Teams compete in the rankings and win rounds,
and a team's score is the sum of its members'.

## Messages, news and events

**Messages** are private messages to any captain, with inbox and sent folders. While you have unread messages, the
**Messages** link in the menu glows red with the number unread. Opening a message marks it read, and "mark all read"
clears the rest. Deleting removes a message from your view only. To delete several at once, tick the boxes on the Inbox
or Sent page (the box in the header ticks them all) and press **Delete selected**, and you are asked to confirm the
number first. A message can be up to 5,000 characters and has to pass the profanity filter, and you can send 30 an hour
(the admin can change that).

**Contacts and blocking** (`/contacts`, or the **Contacts** button on the Inbox, Sent and Compose pages). **Contacts** are
captains you saved so you can pick them when you write a message. Open a captain's profile and press **Add contact** (or
**Remove contact**), or type an exact name on the Contacts page. On **Compose**, click the "To" box to pick one of your
contacts from the list, or start typing a name. The Contacts page lists each contact with a **Message** link, and you can
keep up to 100. A contact is private to you. The other captain is not told, and it does not mean they have saved you.

**Block** a captain, from their profile or the Contacts page, to stop their messages. A message they send you is not
delivered, so it is in no inbox and does not count as unread, and they are not told. To them it looks sent, and it stays
in their Sent folder. Messages from the game (the Galactic Courier) and from the admin are never blocked. Blocking also
removes the captain from your contacts, and you must unblock them before you can add them again. **Unblock** on the
Contacts page or their profile lets new messages through again, though messages sent while they were blocked do not come
back. You can block up to 200 captains, and you cannot add or block yourself. Blocking only affects messages. Apps do the
same through the API (`/api/v1/game/contacts` and `/api/v1/game/blocks`; see the API documentation).

**What the game tells you by message.** The Galactic Courier writes to you when something is done to you or your planets:
when your ship is attacked (or destroyed), when one of your planets is attacked, bombed, captured or scanned, and when a
bounty is placed on you. Each message says who did it, the same way the Attack Logs do, with one exception. A bounty
placed anonymously tells you the amount and nothing about who placed it. If the same thing happens again before you have
read the message, the Courier adds it to that message instead of sending another ("Your ship was attacked 3 times in the
last hour, by Xavier and Yolanda."), as long as the message is less than an hour old. After that, or once you have read it,
the next event gets a new message. Planets are counted one by one, so an attack on one planet and a scan of another are
two messages, and a ship that was destroyed always gets a message of its own. The admin can turn any of these off or
change the hour. Mines and fighters left in a sector do not send one.

**Alerts by email.** If you are not playing when something happens, you can have the alerts emailed to the address on your
account. Tick **Email me alerts while I'm away** under Alert emails on the Status page (it is off until you do, and it is not
there when the server cannot send mail). You count as away once you have not loaded a page for 15 minutes (the admin can
change that). The alerts that come in while you are away are gathered into one email, sent at most once an hour (also the
admin's choice), with a link back to the game. Alerts that come in while you are playing stay in your inbox, the inbox
messages are the same either way, and an alert you have already read in the game is not emailed. Untick the box on the Status page to stop them.

**News** (`/news`, open to everyone, signed in or not). The Galactic News is a daily newspaper, the *Galactic Courier*,
and one page is one day's paper (today's by default). The masthead shows how many happenings the day had (no calendar
date) and the edition. Under it a strip names the round and its day and tallies the day by kind ("2 ships destroyed · 1
planet captured · 3 milestones"). The lead story comes next, which is the newest Courier story unless a captured planet,
a destroyed ship or a galaxy event is newer.

The rest of the paper is in three columns (one on a phone), split into sections. **Front Page** holds Courier stories,
captured planets, galaxy events, round reports and announcements. **Obituaries** lists every destroyed ship, **Honours
Board** carries trade, player and team milestones, and **Federation Bulletin** has wanted notices, rulings and the end of
newbie protection. An icon starts each item in the sections, and names are highlighted. When one ship was destroyed
several times in a day, or one captain took several planets, the paper prints a single line and keeps the single stories
under "the gory details".

**Previous news** and **Newer news** at the bottom move between days (they skip days without news; the address is
`/news?day=N`, with 0 being today), and the filters under the paper (From the Courier, Wire reports, Combat, Milestones,
Events, Federation) keep the day you are reading. Story dates are shown as the **Galactic Standard Date** (GSD, see
below), and hovering one shows the real server date and time. The front page shows the latest three Courier headlines.

When the server has it on, the **Galactic Courier**, an NPC journalist, may ask to interview you, and you can opt out on
the Status page. It asks the NPCs in a big story the same questions, and they answer at once in their own voice (a Raider
sneers, the Federation sounds official), so you may find an NPC's quote in a story next to yours. Yours always comes
first, and an NPC's quote is marked "(NPC)" after its name.

**Universe Time** (Galactic Standard Date, GSD). The game keeps its own made-up calendar. A date reads `GSD D.FF`, where
`D` is the number of days since the universe began, counting from 1 (the first 24 hours are day 1), and `FF` is the
hundredths of the current day, each hundredth being 14.4 minutes (17:33 into a day is `.73`). So `GSD 37.73` is day 37,
.73 into the day. The count starts at the beginning of the current round, so a universe reset starts again at day 1. The
current date sits next to the game's name at the top of every page, and the news shows each story's GSD instead of a
clock date. Hover either one for the real server date and time. News from before the universe began shows as `1.00`.

**Events** (`/events`). Each hour may bring a local event (a space plague, a plasma storm, a meteor swarm, a colonist
boom, a port windfall or a pirate raid). Now and then a galaxy-wide event runs for 12-48 hours (a trade boom, a turn
surge, a harvest season or a Federation amnesty). Active events show as a banner on every page.

**Pirate raids.** A pirate raid hits a planet holding a fortune (1,000,000,000 credits or more by default), whoever owns
it. Newbie protection does not help, and NPC planets are targets too. The pirates take 1-20% of the planet's credits
(half as much if the planet has a base). Fighters and torpedoes protect the planet: each 10,000 fighters, with every
torpedo counting as two fighters, gives a 1% chance to drive the pirates off, up to 75%. A repelled raid takes no credits
but costs the planet 1-10% of its fighters. The owner gets a Courier message either way, and the raid is reported in the
news. Moving credits off a rich planet (through the bank, or by spending them) is the surest defence.

**NPCs.** The galaxy is shared with NPC factions (Merchant Guild traders, Federation Police, Xenobe Raiders and Free
Captains) who follow mostly the same rules as players. They repair at their home base, and very rich ones are taxed.
Some of them settle free planets (see NPC-held planets above).

## Rankings and profiles

**Rankings** (open to everyone, signed in or not) show the top 100 captains, sorted by score, turns used, last login,
alignment, team or efficiency, along with the top 20 teams by total score and the NPC factions. A captain's score grows
with their net worth.

A ship that has been destroyed stays on the list, marked **Destroyed**, and keeps the score it had at that moment. The score
does not change while the ship is destroyed, so it slowly slips down the board as other captains grow. Once you start over
(escape pod, free rebuild or the Ironman restart), your new ship is scored the usual way again. A captain who starts over from the start-over page is a new captain with a new name, and the old one stays on the list with their frozen score. A destroyed
captain's score still counts toward their team's total.

**Damage.** Next to Score, the Rankings page has a **Damage** tab for the captains who fight rather than trade. Every ship
keeps four totals for the round: ships it destroyed, enemy fighters it destroyed in ship fights, planet fighters it shot
down (in planet attacks and bombing runs), and planets it captured. The damage score adds them up, by default 100 for each
ship, 1 for each fighter, 1 for each planet fighter and 50 for each planet taken, and the tab lists the four totals beside it.
You get credit for what you shoot when you are attacked too, and a ship your planet or your sector fighters and mines
destroy counts for you. Your own ship being destroyed, scuttled or caught by someone else's defences counts for nothing, and
neither do rogue defences. The totals belong to the round: they start over when the admin makes a new universe, but
scuttling your ship or starting over after a knock-out in Sudden Death / Ironman does not clear them. Your damage score and
totals are also on your profile. Some games switch the ranking off, and then the tab and the profile lines are not there.

**Profiles.** Click a name for a captain's team, alignment, statistics (with the damage score and its four totals),
milestones, badges and whether they are online (active in the last 5 minutes). On another captain's profile, **Add contact** and **Block** save them as a contact or stop their
messages (see Messages above).

**Search.** The box in the menu (and the page it opens, `/player/search`) is one search for everything you may see. Type
at least 2 characters (one digit finds the sector with that number). Results come grouped by kind, each linking to its
page, with up to 10 of each kind:

- **Players** are found by captain name, as before.
- **Planets** are found by name, but only the ones you may see: your own (which opens Manage), planets your teammates
  share with the team, planets in the sector you are in, and planets you have scanned. Another captain's planet you have
  never seen is never listed, whatever its name. A planet elsewhere opens its sector on the galaxy map.
- **Sectors** are found by number ("12" or "sector 12") or by name, with only what the galaxy map shows you. With Blind
  Navigation on, a sector you have not charted has no searchable name and is found by its number only, as "not charted".
- **Messages** are your own, found by subject or by the other captain's name. Messages you deleted, and other captains'
  mail, are never searched. Each result opens the message.

The search is on the web only, and the API has no player search.

## Rounds and winning

The game is played in **rounds**. The **Round** page shows the mode, the time left, how to win and the team standings,
and the main page shows your progress. When the mode or a modifier changes a rule, the page it applies to says so at the
top (the ceasefire on Combat, for example, or the scan odds on Main when you carry contraband), and the Round page lists
every rule in force. When a round ends, the winning team and the top 10 go to the **Hall of Fame**, and the game is
locked until the next round starts. Each mode, map layout and modifier is explained in
[ROUNDS_AND_MODES.md](ROUNDS_AND_MODES.md).

## Strategy tips

Start by trading to build capital. A route between two ports that buy each other's products pays on every trip. Put
your credits in the IGB, where they earn interest and are not lost with your ship (except in Sudden Death).

Upgrade your hull for cargo when you are trading, your engines for realspace and escaping, and your shields and armour
before you fight. Scan before you jump into unknown sectors, and read your attack logs to find out who is hunting you.

Join a team, since rounds are won by teams and teammates share planets, routes and a treasury. Settle planets and feed
them, because a well-run planet keeps producing while you are away. And mind your alignment: an outlaw pays more, loses
Federation protection and attracts police and bounty hunters.
