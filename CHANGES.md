# RoadPVP — Territory War, World Boss, Bank, Auction House, Forge, Chests, Marketplace, Legendary Sets, Guild Camp, Game Settings panel, bug fixes, dashboard design + Mystic Level

This package contains every file that differs from the original files you sent me (`menu.zip`, `ui.zip`, `shop.zip`, `sf.zip`). It also includes the earlier V2 changes, so you do not need to upload the V2 package first.

## Install (in this order)
1. **Back up** the whole site folder (at least `/res/ui`, `/menu`, `/shop`, `/sf`, `req.php`, `index.php`, `info.php`, `.htaccess`).
2. Upload everything in this package to the same paths: the folders `res/`, `menu/`, `shop/`, `sf/` and the root files `req.php`, `index.php`, `info.php`, `.htaccess`. Do **not** upload `sql/` or this file.
   `res/sfgame3/assets/…/WebGL/items/` replaces 17 item picture files of the game (Legendary Sets) — back up that `items` folder first.
   `res/sfgame3/lang/15.200/` replaces the 21 game language files (new names for the set items) — back up that folder first.
3. Make sure PHP can **write** to `sf/` (the panel creates `sf/data/` for its settings file). The `sf/` folder stays closed to browsers.
4. Open **Admin → Game Settings → Editors** and press **"Only I can edit"**.
5. Optional: delete `sf/test_bard.php` (an old test file).

`settings.php` and the game code (`Build/`) were **not** changed. Only item pictures in `assets/` and item names in `lang/15.200/` were replaced. `config1.php` was not changed either.
The Mystic SQL file is still included; you only need it if you prefer to create the columns by hand.

---

## 1. Mystic Level (God Mayhem renamed and reworked)

| Setting (`shop/godmayhem.config.php` → `mystic`) | Value |
|---|---|
| `enabled` | `true` (set it to `false` to get the old God Mayhem back exactly as it was) |
| `unlock_level` | 393 |
| `xp_per_level` | 1,500,000,000 |
| `points_per_level` | 1 |
| `reset_cost_mush` | 500 |

**How it works**
- From level 393, **every XP a player earns** is also added to their Mystic XP. That includes XP above the level cap, which used to be burned. The hook is a single atomic query in `Account::addExp()` (`sf/account.php`). It runs after boosts and the single-grant XP cap, and before the level loop. It never breaks gameplay: if the columns are missing it does nothing.
- Mystic Level = `floor(mystic_exp / 1.5B)`, and each level gives 1 point. Points come **only** from Mystic XP. Donations, quests and fight counters no longer give points.
- The 26 bonuses are unchanged, and so is their in-game wiring (`gm_mult` / `gm_bonus` in `req.php` and `sf/simulate.php`). In Mystic mode the following no longer apply to bonuses: god choice, loyalty decay, the "strongest god" bonus, doctrines, relics, contracts, trials and seasons. Their tables are **not** deleted.
- **Batch upgrade ("cart"):** players choose levels on several bonuses and confirm once. Everything runs in one transaction, under a row lock, with a conditional debit. Either all of it is applied or none of it is.
- **Reset all bonuses:** costs 500 mushrooms, deducted conditionally. All spent points are refunded, and the reset is logged.
- Old links (`godmayhem`) are redirected to `mystic`. The War of Gods tab in the Adventure Hub is hidden.
- **Admin:** a new **Admin Panel → Mystic Level** page lets you find a player, set or add Mystic levels, reset their bonuses for free, and see the top 20 players and recent activity. Every action is written to both `admin_audit` and `mystic_log`.

**Files**
- `sf/mystic.php` (new): the engine.
- `sf/godmayhem.php`: Mystic-mode branches for points earned, bonuses and buying.
- `sf/account.php`: the XP hook.
- `shop/godmayhem.config.php`: Mystic settings, plus a category, icon and description for each bonus.
- `shop/pages/mystic.php` (new): the player page.
- `shop/index.php`: page registration and the redirect.
- `menu/config.php`: the menu entry (in the Character group) and the redirect.
- `menu/sections/admin/mystic.php` (new) and `sf/admin.php`: the admin page.
- `shop/pages/liveops.php`: hides War of Gods.

## 2. Design (dashboard layout, modelled on your reference screenshots)
The layout was rebuilt from the screenshots with all-new code. No files from the other site were used.
- **Theme** (`res/ui/gameframe.css`): navy background, amber titles, indigo numbers, purple→indigo buttons, and the Inter font (self-hosted). Every shop item tile (`.item`) now shows as a **horizontal card**: icon on the left, title, description, price at the bottom left, and the button at the bottom right. All shop pages get this through CSS alone.
- **Shell** (`menu/index.php`, `res/ui/menu-compact.css/js`):
  - Left sidebar: server statistics, a Refresh button, the Hellevator box, a click-sound toggle, Support, and Get Premium.
  - Centre header: `[Lv N] NAME` and every resource in one bar.
  - All pages shown as pills. Premium and Mystic Level are highlighted.
  - A purple title banner above the content.
  - Ctrl K still opens a hidden page search.
- **Mystic Level page** (`shop/pages/mystic.php`): "Current Mystic Level" with the XP bar; "Exchange Points for Bonuses" with a Reset button (500 mushrooms, asks for confirmation); one card per bonus showing current/max value, value per upgrade, upgrade count and cost, with an amount box and an Upgrade button.
- **Mystic Ranking** (`shop/pages/mysticrank.php`, new): your rank and the top 50.
- **Home** (`menu/sections/overview.php`): adds a Mystic Level card.
- **Tavern** (`shop/pages/tavern.php`): descriptive titles and a "Description:" label. Buying is unchanged.
- `menu/wallet.php`: returns raw numbers, plus server stats for the Refresh button.


### Fix: Mystic "Base attributes" now shows in the game
- `sf/player.php`: the Mystic `base_stats` bonus is applied in `getTotalStats()` (next to the premium +10%). It now raises attributes, HP and damage in every fight.
- `sf/account.php`: the green bonus number on the character screen now includes the percentage bonuses (Mystic + premium).
- `sf/simulate.php`: removed the old fight-only multiplier so the bonus is not counted twice.


### Design v2 (closer to the reference)
- Sizes, colours and spacing now use the exact values measured from your saved pages (Tailwind slate/indigo/purple/amber scale, Inter font, text-xs pills, 288px sidebar, 2xl rounded sections).
- Page pills follow the reference order with emoji icons; Milestones (gold) and Premium (green) are highlighted.
- Shop cards: 64px icon box, 18px amber title, small description, one footer row (price left, button right).
- Mystic Level page: 96px icons, 2 columns, 32px XP bar — same layout as the reference.

### Fix: Tavern XP bonus visible at high level
- `sf/account.php`: the Tavern XP bonus also raises the per-quest XP ceiling (20% of a level, up to ×2), the same way the gold bonus already did. Before, high-level quests were already at the ceiling, so the bonus never showed.


## 3. Admin → Game Settings (new)
One page to change server rules without editing files. **One set of values for every world.**
- **Game settings:** 174 settings in 14 groups (tavern & quests, economy, events, premium, arena/runes, dungeons, underworld, Hellevator, legendary, portraits, accounts, anti-cheat, payments, server). Each shows its default from `settings.php`, the allowed range, and a "back to default" box. Search box on top. Settings with a big effect ask for confirmation.
- **Shop prices:** every price and amount of `shop/config.php` (235 values).
- **Mystic Level:** unlock level, XP per level, points per level, reset price, and max / per-level / cost of every bonus.
- **Editors:** who may change things, written as `world:player-id` (IDs differ per world). While the list is empty every admin can edit — lock it to yourself first. Everyone else can only look.
- **History & backups:** every change (who, when, from → to, all worlds), automatic backup before every save (newest 50), restore, export/import, and "Back to settings.php".
- Values that used to be fixed in the code are now settings: mushrooms per find (normal 1 / event days 10), which events count as mushroom days, pet food on those days, honor per quest (10), beers per day, thirst per beer, the "no beer above 4800 thirst" rule, beer price, and the web-shop thirst limit.
- How it works: `sf/data/live_settings.json` holds only what you changed; `settings.php` keeps the defaults. Delete the JSON file and everything is back to `settings.php`. Code: `sf/live_settings.php`, `sf/live_settings_registry.php`, `menu/sections/admin/gamesettings.php`.
- The daily event rotation still controls the event and the quest XP/gold/epic multipliers. To set those by hand, turn off "Change the event every day" in the panel.

## 4. Bug fixes (from the audit)
1. Mystic "extra mushrooms from tavern quests" was shown but never saved — now saved (`sf/account.php`). Same problem found and fixed for Mystic "tavern honor": the database always got +10.
2. Event 104 never gave its 10 mushrooms + pet food (undefined variable) — fixed.
3. Web-shop thirst had no limit — limit added (default 1,000), checked inside the database update.
4. Shop purchases now take the same per-player lock as game requests, so a running game request can no longer overwrite a purchase (`shop/index.php`).
5. Beer rules now use `$beerThirstSeconds` and `$dailyBeerLimit` (they were ignored) plus the new settings.
6. Guild chat: the first message after a chat is emptied crashed (`sf/chat.php`, `sf/util.php`).
7. About 10 game actions crashed on missing/invalid data (hall of fame lists, guild actions without a guild, guild mail, underworld gather, witch enchant, shop reroll) — input checks added (`req.php`).
8. Crypto payments are hidden (instead of crashing) when the PHP `gmp` extension is off.
9. Face change (`playersetface`) saved any text and took a mushroom even at 0 — now checked.
10. `.htaccess`: `.dat` files are blocked (`log.dat` holds session ids when request logging is on).
11. Game page (`index.php`): the shop/payment watcher no longer reads the 74 MB / 21 MB game downloads as text (lighter loading, especially on phones).
12. Game page IP ban: blocks only when every account on that IP is banned.
13. Game page: the original publisher's ad/conversion pixels, `google-site-verification` and `apple-itunes-app` tags removed.
14. `info.php`: announcement text is cleaned with a real HTML parser (`sf/html_sanitize.php`).
Small: English ban/maintenance texts, stray `<??>` removed, the text-selection colour no longer affects the game page.


### Guilds: no 24-hour wait (new setting)
- New members can donate, attack, defend, raid and enter the guild portal right away. The wait is now **Admin → Game Settings → Guilds → "Hours in a guild before guild actions"**, default **0**. Set 24 to get the original rule back. Bots follow the same value (`sf/guild.php`, `sf/autoplayer_behaviour.php`).


## 5. Mystic "gold limit": two upgrades
- `tavern_gold_cap` now goes to 20,000,000 (2 upgrades × 10,000,000).
- The gold-limit upgrades (and the Guild Camp Secret Vault) are added **on top** of the 20M hard limit, so each upgrade really adds gold.
- The game client can only **show** about 20M gold per quest. Anything above is still **paid** when the quest is finished: the quest window shows 20M, the player receives e.g. 30M. Tested with a real quest (shown 20M, paid 40M, anti-cheat accepted it).

## 6. Guild Camp (new page + admin page)
- Menu → **Guild Camp**: guild treasury (members deposit gold, mushrooms, wood, stone, souls, metal, arcane, lucky coins), 11 buildings up to level 50, Camp Power and ranking, activity and contributions, information.
- Only the guild leader upgrades (setting: officers too). One building under construction at a time (setting). Camp Quarters limits the other buildings (setting).
- Numbers measured from the reference page and matching it exactly: cost = 1,000,000 gold × 1.15^level (others = gold ÷ 4,000 / 4 / 10 / 10 / 20 / 40 / 10,000), build time = 150 s × 1.15^level − Camp Builder %, power = 2 × levels. Example: level 45 → 538,769,268 gold and 12h 47m 45s with Camp Builder 43 — the same as their page.
- Bonuses for every member: Guardhouse (guard gold), Training Camp (base attributes), Laundry (Arena Manager money), Blacksmith (fight damage), Citadel (tavern honor %), Secret Vault (tavern gold limit %), Armory (item attributes), Jeweler (gem mine gem value), Treasurer (metal & arcane from dismantling — this server's tavern does not give metal/arcane), Camp Builder (build time).
- All numbers: Admin → Game Settings → **Guild Camp**. Admin → **Guild Camp**: set building levels, change a treasury, finish a construction.
- Tables are created automatically on first use: `guild_camp_buildings`, `guild_camp_treasury`, `guild_camp_contrib`, `guild_camp_log`.
- Also fixed: a guild member without a fortress row crashed the guild's Hall of Knights total.

## 7. Legendary Sets — Infernal Dragon (warrior)
- **New art in the game:** 6 legendary pictures were replaced with your Infernal Dragon designs: weapon (legendary picture 103), shield (103), helmet (103), armor (106), boots (107), talisman (107). Normal and small (`_sd`) sizes, and the big legendary view for weapon, shield and talisman.
  This also puts the warrior weapons back to their original colours (the colour test is undone).
- **Set bonus** (sf/item_sets.php), highest tier reached counts:
  2 pieces: +10% all attributes · 4 pieces: +25% attributes, +10% damage · 6 pieces: +50% attributes, +25% damage.
  Attributes go through the same place as premium and Mystic, so they show on the character screen (bonus column), raise HP and count in every fight. Damage is added to fight damage.
- **Menu → Legendary Sets:** shows the pieces worn / in the backpack / missing, the active tier, and the exact attribute points the set adds right now ("You wear 4 legendary pieces, so you get +25% …").
- **Admin → Legendary Sets:** give one piece or every missing piece to a player. A piece is a legendary item at the player's level; it goes into the first free bag or fortress-chest slot.
- **Admin → Game Settings → Legendary sets:** all bonus values, and an on/off switch.
- The set pictures can no longer appear as random legendary drops for warriors (talisman: for everyone), so pieces only come from the admin page for now (later: fusion / market).
- Gloves, belt, necklace and ring are not part of the set yet (no art yet). Mage and scout legendary helmet/armor/boots share the big legendary picture with warriors, so those 3 big pictures were left unchanged.

### Set items have their own names in the game
The 6 pieces are now called Infernal Dragon Greatsword / Aegis / Helm / Plate / Treads and Eye of the Infernal Dragon, and their in-game tooltip lists the set bonus (all 21 game languages, English text). The game reloads language files once a day — clear the cache to see it at once.
If you change the bonus numbers in Game Settings, the tooltip text still shows the default numbers (the Legendary Sets page always shows the real ones).

## 8. Chests (new page + admin page)
- **Guild wars:** when a guild wins a guild war (not a raid), **every member gets 20 War Chests** (setting; option: only members who joined the fight). One grant per fight — a repeated request can never give them twice. World Activity bots get none.
- **Menu → Chests:** open 1 or 10 at a time with a reveal animation. War Chest: gold, metal, arcane, wood, stone, souls, hourglasses, mushrooms, lucky coins, epic items, legendary items, an **Infernal Dragon set piece** (rare) or a **Dragon Chest** (jackpot). Dragon Chest: much better odds for legendary items and set pieces.
- **Exact odds** are shown on the page (computed from the same table that rolls). **Pity:** a legendary is guaranteed after 40 War Chests without one; a set piece after 8 Dragon Chests without one. Set pieces from chests are a piece you are still missing first (setting).
- Items go into the backpack; if it is full they wait in **Storage** (on the Chests page) — opening never fails or rerolls because the bag is full.
- Live feed of the server's big finds, your history, and where your chests came from.
- **Admin → Chests:** give chests to a player or to every member of a guild; overview of what was opened. All odds: **Game Settings → Chests** (a weight per reward).

## 9. Marketplace (new page + admin page)
- **Menu → Marketplace:** players sell equipment, gems and resources (metal, arcane, wood, stone, souls, hourglasses) to each other.
- Tabs: **Items** (search, type, rarity, class, gold/mushroom price, sorting, pages), **Resources** (cheapest per unit first), **Sell** (your backpack and fortress chest, with recent sale prices), **My offers** (cancel, sold to whom, what you got).
- **Safe by design:** an item leaves the backpack the moment it is put up for sale (no double selling); a purchase is one database transaction and only one buyer can win (tested with 3 buys at the same moment); the seller's money waits in the **market wallet** and he presses **Collect** (also gets back expired or cancelled goods).
- Rules (Game Settings → Marketplace): 5% sales tax (removed from the game), 10 offers per player, up to 3 days, level 50+, mushroom prices only for legendary and set items, price limits, **no trading between accounts on the same network**, lucky coins off. Gold and mushrooms themselves cannot be sold.
- Pages use the real item pictures and names of the game (exported to `res/ui/items/`, 1,929 pictures).
- **Admin → Marketplace:** all offers and sales, search by player or item, remove an offer (the seller gets it back), tax collected.
- Every page form has a token, so another website cannot make a logged-in player buy or open anything.
- Tables are created automatically: `sf_chest_inv`, `sf_chest_grants`, `sf_chest_opens`, `sf_chest_pity`, `sf_market_listings`, `sf_market_wallet`, `sf_item_storage`.

## 10. Territory War — "Ashkar, the Shattered Realm" (new page + admin page)
- **Menu → Territory War:** a live hex map of 19 regions around the Dragon Throne. Every region gives its bonus to all members of the guild that holds it — quest gold, quest XP, damage, attributes, wood & stone, souls, Arena Manager money, guard gold, gold pit, academy XP, honor or a mushroom per quest. These go through the game's own bonus system, so they work **inside the game**.
- **How it is fought — with the game's own guild wars:** the guild **leader picks a target** on the map (it must border the guild's land; without land, start on the outer ring; the Throne needs 3 inner regions). Every guild war the guild **wins against the target's owner breaks one wall**; neutral regions are sieged by winning **guild raids**. The last wall falls → the region is captured, gets a 24h shield, and both guilds get an **in-game mail**.
- Leaders **raise walls** with gold from the Guild Camp treasury. Max 6 regions per guild.
- **Seasons (28 days):** points = hours held × region value. At the end #1 gets 3 Dragon + 40 War Chests per member, #2 1 + 25, #3 15 War Chests, every other guild with land 5; then the map resets.
- War log, season ranking, guild bonuses on the page. **Admin → Territory War:** set any region's owner/wall, end the season now, clear targets. All numbers: **Game Settings → Territory War**.

## 11. World Boss (new page + admin page)
- One giant boss for the whole server (6 bosses in rotation, each weak to one class family: +50% damage). Attack once per hour for free, extra attacks for 5 mushrooms.
- Damage comes from the player's **real attributes and weapon**, with every damage bonus of the game (Mystic, Guild Camp, sets, territory) — 10 hits with critical hits shown on the page.
- **When it dies:** Dragon and War Chests by damage rank (champion, top 3, top 10, everyone), a 2B gold pool shared by damage, +1 Dragon Chest for the killing blow, and an in-game mail to every fighter. If it flees after 7 days: 1 War Chest each. A new boss appears 12 hours later.
- **Admin → World Boss:** summon a boss (choose it and its HP), change HP, kill it (rewards) or let it flee. Numbers: **Game Settings → World Boss**.

## 12. Bank of Ashkar (new page + admin page)
- **Fixed deposits** (3 / 7 / 14 days: 2% / 6% / 15%); above 100M the rate is 40% of normal so the rich cannot grow without limit; breaking early: no interest and a 2% fee. Up to 3 deposits.
- **Loans** against an epic / legendary / set item (the bank keeps the item). 10% interest, 7 days. Not repaid → the bank keeps the item and sells it at the Auction House.
- **Guild bonds:** a leader raises gold for the Guild Camp treasury; members buy the bond; at maturity the treasury repays them with interest — or the guild **defaults** (shown in its credit history). Tested: 50M raised, 55M repaid.
- **Boss fund:** invest gold on the World Boss — killed: +30%, fled: −20%. Closes below 50% boss HP.
- **Admin → Bank:** everything the bank holds and owes. Numbers: **Game Settings → Bank**.

## 13. Auction House (new page + admin page)
- **English auctions** with proxy bidding (you enter your maximum, the house bids only what is needed; your maximum is held and comes back the moment you are outbid), anti-sniping (a bid in the last 2 minutes extends the auction).
- **Dutch auctions:** the price drops 5% every 30 minutes until someone buys.
- Lots are created automatically: 2 daily English lots (legendary item, Dragon Chest bundle or set piece), 1 Dutch lot, and a weekly **Grand Auction** (a set piece, 72h). Prices follow the server's economy. The winning price leaves the game (gold sink).
- **Admin → Auction House:** put up any lot, cancel a lot (the leader gets his gold back). Numbers: **Game Settings → Auction House**.

## 14. The Forge — crafting (new page)
- **Dismantle** items into Common / Epic / Legendary Essence and Dragon Scales.
- **Forge** an epic of the type you choose · **Fuse** three epics of the same type into a legendary · **Dragon Forge** a piece of the Infernal Dragon set · **Reforge** the attributes of an epic/legendary/set item (look, gem and upgrades stay) · **Transmute** materials up the ladder.
- All costs: **Game Settings → Forge**.

### Shared by these systems
- Money owed to a player (bank interest, auction refunds, bond repayments, boss gold) waits in a **"Waiting for you" box** with a Collect button on these pages — it is never written into a player row while he might be playing.
- New tables (created automatically): `sf_payouts`, `sf_terr_*`, `sf_boss*`, `sf_bank_*`, `sf_auc_*`, `sf_craft_*`.
- Boss pictures: `res/ui/boss/`.

## Test checklist
- [ ] Admin → Game Settings opens; change "Beers per day", drink beer in the game, set it back.
- [ ] Editors → "Only I can edit"; a second admin sees "View only".
- [ ] Menu: page pills, browser Back/Forward, Refresh statistics, click-sound toggle, and the phone layout.
- [ ] Mystic: a level 393+ character gains Mystic XP from quests and dungeons; the level goes up every 1.5B XP.
- [ ] Mystic: a batch upgrade spends the correct points; going over the max or over your points is refused with nothing spent.
- [ ] Mystic: reset removes 500 mushrooms and refunds the points; with fewer than 500 mushrooms it is refused.
- [ ] In game: a bought bonus works (for example Tavern XP or Tavern gold on the next quest).
- [ ] Admin → Mystic Level: set level, add levels, free reset; the entries appear in Audit Log.
- [ ] Tavern and Hellevator purchases still work.
- [ ] Payment pages and admin sub-pages look right with the new theme.
- [ ] Legendary Sets: back up `res/sfgame3/assets/…/WebGL/items`, upload, clear the game cache (F12 → Application → Clear site data) or use a private window.
- [ ] Admin → Legendary Sets → give the pieces to a warrior; in the game they show the dragon pictures; wear 2, 4 and 6 and check the bonus column and Menu → Legendary Sets.
- [ ] Chests: Admin → Chests → give 20 War Chests to yourself; open 1 and 10; check gold/items in the game; win a guild war and check every member got 20.
- [ ] Marketplace: with two accounts on different networks, sell an item and some metal with one, buy with the other, then Collect with the seller.
- [ ] Territory War: as guild leader pick an outer region, win a guild raid in the game → the region is yours and the mail arrives; check its bonus (e.g. quest gold).
- [ ] World Boss: attack, then Admin → World Boss → Kill now; check chests, gold (Collect) and the mail.
- [ ] Bank: open a deposit, take a loan with an epic item and repay it; Auction House: bid with two accounts; Forge: dismantle, forge, fuse three epics.
