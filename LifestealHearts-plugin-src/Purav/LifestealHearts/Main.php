<?php

declare(strict_types=1);

namespace Purav\LifestealHearts;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\entity\projectile\Projectile;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\Listener;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\event\player\PlayerDeathEvent;
use pocketmine\event\player\PlayerItemConsumeEvent;
use pocketmine\event\player\PlayerItemUseEvent;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerRespawnEvent;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\utils\Config;
use pocketmine\utils\TextFormat;
use function is_int;
use function max;
use function min;
use function random_int;
use function stripos;
use function strtolower;
use function time;

class Main extends PluginBase implements Listener {

    private Config $store;
    /** @var array<string, array{0:string,1:int}> victimKey => [attackerName, time] */
    private array $lastAttacker = [];
    /** @var array<string, int> playerKey => last mining heart time */
    private array $lastMineHeart = [];
    /** @var array<string, int> playerKey => last consume tick-time (dedupe ItemUse+Consume) */
    private array $lastConsume = [];

    public function onEnable(): void {
        $this->saveDefaultConfig();
        $this->store = new Config($this->getDataFolder() . "players.yml", Config::YAML, []);
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
        $this->getLogger()->info(TextFormat::GREEN . "LifestealHearts loaded! Private Lifesteal mode ON.");
    }

    public function onDisable(): void {
        if (isset($this->store)) {
            $this->store->save();
        }
    }

    private function keyOf(Player $p): string {
        $xuid = $p->getXuid();
        return $xuid !== "" ? "x" . $xuid : "u" . $p->getUniqueId()->toString();
    }

    private function cfgInt(string $k, int $def): int {
        $v = $this->getConfig()->get($k, $def);
        return is_int($v) ? $v : (int) $v;
    }

    public function getHearts(Player $p): int {
        $stored = $this->store->get($this->keyOf($p));
        if ($stored === null) {
            return $this->cfgInt("start-hearts", 10);
        }
        return max($this->cfgInt("min-hearts", 1), min($this->cfgInt("max-hearts", 20), (int) $stored));
    }

    public function setHearts(Player $p, int $hearts, bool $healDelta = false): void {
        $hearts = max($this->cfgInt("min-hearts", 1), min($this->cfgInt("max-hearts", 20), $hearts));
        $old = $p->isOnline() ? $this->getHearts($p) : $hearts;
        $this->store->set($this->keyOf($p), $hearts);
        $this->store->save();
        if ($p->isOnline()) {
            $this->applyHearts($p);
            if ($healDelta && $hearts > $old) {
                $p->setHealth(min($hearts * 2, $p->getHealth() + ($hearts - $old) * 2));
            }
            if ($p->getHealth() > $hearts * 2) {
                $p->setHealth($hearts * 2);
            }
        }
    }

    public function applyHearts(Player $p): void {
        $hp = $this->getHearts($p) * 2;
        $p->setMaxHealth($hp);
        if ($p->getHealth() > $hp) {
            $p->setHealth($hp);
        }
    }

    public function makeHeartItem(int $amount = 1): Item {
        $item = VanillaItems::GOLDEN_APPLE();
        $item->setCount($amount);
        $item->setCustomName(TextFormat::RED . "Lifesteal Heart");
        $item->setLore([TextFormat::GRAY . "Right-click / khao: +1 Heart (permanent)", TextFormat::GRAY . "Kill karne ya mining se milta hai"]);
        $item->getNamedTag()->setString("lifesteal_heart", "1");
        return $item;
    }

    private function isHeartItem(Item $item): bool {
        return $item->getNamedTag()->getString("lifesteal_heart", "") === "1";
    }

    private static function msg(string $s): string {
        return TextFormat::RED . "[Lifesteal] " . TextFormat::WHITE . $s;
    }

    public function onJoin(PlayerJoinEvent $ev): void {
        $p = $ev->getPlayer();
        $key = $this->keyOf($p);
        $isNew = !$this->store->exists($key);
        if ($isNew) {
            $this->store->set($key, $this->cfgInt("start-hearts", 10));
            $this->store->save();
        }
        $this->applyHearts($p);
        if ($isNew) {
            if ($this->getConfig()->get("welcome-heart", true)) {
                $p->getInventory()->addItem($this->makeHeartItem(1));
            }
            $p->sendMessage(self::msg("Welcome bhai! Tujhe 1x Custom Heart mila hai - use kha le, +1 heart permanent milega."));
            $p->sendMessage(self::msg("Rules: Player ko kill kar = +1 heart, marne par = -1 heart. Mining se bhi heart mil sakta hai. /lshelp dekho."));
            $p->sendTitle(TextFormat::RED . "LIFE STEAL", TextFormat::WHITE . "Welcome! 1 Custom Heart tumhare inventory me hai");
        }
    }

    public function onRespawn(PlayerRespawnEvent $ev): void {
        $p = $ev->getPlayer();
        $this->applyHearts($p);
        // Respawn ke baad attributes reset hote hain, isliye delayed re-apply safety ke liye
        $this->getScheduler()->scheduleDelayedTask(new class($this, $p) extends \pocketmine\scheduler\Task {
            public function __construct(private Main $plugin, private Player $player) {}
            public function onRun(): void {
                if ($this->player->isOnline()) {
                    $this->player->setHealth($this->plugin->getHearts($this->player) * 2);
                    $this->plugin->applyHearts($this->player);
                }
            }
        }, 5);
    }

    /** Killer pakdo victim ke liye */
    public function onDamage(EntityDamageByEntityEvent $ev): void {
        $victim = $ev->getEntity();
        if (!$victim instanceof Player) {
            return;
        }
        $attacker = $this->resolveAttacker($ev);
        if ($attacker !== null && $attacker !== $victim) {
            $this->lastAttacker[$this->keyOf($victim)] = [$attacker->getName(), time()];
        }
    }

    private function resolveAttacker(EntityDamageByEntityEvent $ev): ?Player {
        $damager = $ev->getDamager();
        if ($damager instanceof Player) {
            return $damager;
        }
        if ($ev instanceof EntityDamageByChildEntityEvent) {
            $child = $ev->getChild();
            if ($child instanceof Projectile) {
                $owner = $child->getOwningEntity();
                if ($owner instanceof Player) {
                    return $owner;
                }
            }
        }
        return null;
    }

    public function onDeath(PlayerDeathEvent $ev): void {
        $victim = $ev->getPlayer();
        $vKey = $this->keyOf($victim);
        $killer = null;
        if (isset($this->lastAttacker[$vKey]) && time() - $this->lastAttacker[$vKey][1] <= 10) {
            $killer = $this->getServer()->getPlayerExact($this->lastAttacker[$vKey][0]);
        }
        unset($this->lastAttacker[$vKey]);

        $vHearts = $this->getHearts($victim);
        $min = $this->cfgInt("min-hearts", 1);

        if ($killer !== null && $killer !== $victim && $vHearts > $min) {
            $this->setHearts($victim, $vHearts - 1);
            $this->setHearts($killer, $this->getHearts($killer) + 1, true);
            $this->getServer()->broadcastMessage(self::msg(TextFormat::RED . $killer->getName() . TextFormat::WHITE . " ne " . TextFormat::RED . $victim->getName() . TextFormat::WHITE . " ka 1 heart steal kar liya!"));
            $killer->sendMessage(self::msg("Kill! +1 Heart mila. Ab tumhare hearts: " . $this->getHearts($killer)));
        } elseif ($this->getConfig()->get("lose-heart-on-any-death", true) && $vHearts > $min) {
            $this->setHearts($victim, $vHearts - 1);
            if ($this->getConfig()->get("drop-heart-on-nonplayer-death", true)) {
                $drops = $ev->getDrops();
                $drops[] = $this->makeHeartItem(1);
                $ev->setDrops($drops);
            }
            $victim->sendMessage(self::msg("Tum mar gaye, -1 Heart. Death spot par 1 Heart drop hua hai."));
            if ($killer === null || $killer === $victim) {
                $this->getServer()->broadcastMessage(self::msg($victim->getName() . " ka 1 heart gir gaya (death spot par heart drop hua)"));
            }
        } else {
            $victim->sendMessage(self::msg("Tum minimum hearts (" . $min . ") par ho, isliye heart nahi kata."));
        }
    }

    private function tryConsumeHeart(Player $p, Item $item): bool {
        if (!$this->isHeartItem($item)) {
            return false;
        }
        $key = $this->keyOf($p);
        $now = time();
        if (isset($this->lastConsume[$key]) && $now - $this->lastConsume[$key] < 1) {
            return true; // dedupe, already consumed in same second
        }
        $max = $this->cfgInt("max-hearts", 20);
        if ($this->getHearts($p) >= $max) {
            $p->sendMessage(self::msg("Max hearts (" . $max . ") ho gaye! Heart waste nahi hoga."));
            return true; // cancel use, item bacha rahega
        }
        $this->lastConsume[$key] = $now;
        // Haath wala item 1 kam karo
        $inv = $p->getInventory();
        $held = $inv->getItemInHand();
        if ($held->getCount() > 1) {
            $held->setCount($held->getCount() - 1);
            $inv->setItem($inv->getHeldItemIndex(), $held);
        } else {
            $inv->removeItem($held);
        }
        $this->setHearts($p, $this->getHearts($p) + 1, true);
        $p->sendMessage(self::msg("+1 Heart! Ab tumhare hearts: " . $this->getHearts($p) . " (" . ($this->getHearts($p) * 2) . " HP)"));
        return true;
    }

    public function onItemUse(PlayerItemUseEvent $ev): void {
        if ($this->tryConsumeHeart($ev->getPlayer(), $ev->getItem())) {
            $ev->cancel();
        }
    }

    public function onItemConsume(PlayerItemConsumeEvent $ev): void {
        // ItemUse cancel hone par ye normally nahi aayega; safety dedupe ke saath
        if ($this->isHeartItem($ev->getItem())) {
            $ev->cancel();
            $this->tryConsumeHeart($ev->getPlayer(), $ev->getItem());
        }
    }

    public function onBreak(BlockBreakEvent $ev): void {
        if ($ev->isCancelled()) {
            return;
        }
        $p = $ev->getPlayer();
        if ($p->isCreative() || $p->isSpectator()) {
            return;
        }
        $key = $this->keyOf($p);
        $cd = $this->cfgInt("mining-cooldown-seconds", 20);
        if (isset($this->lastMineHeart[$key]) && time() - $this->lastMineHeart[$key] < $cd) {
            return;
        }
        $name = $ev->getBlock()->getName();
        $chances = $this->getConfig()->get("mining-chances", []);
        $chance = 0;
        if (stripos($name, "Ancient Debris") !== false) {
            $chance = (int) ($chances["ancient-debris"] ?? 15);
        } elseif (stripos($name, "Emerald Ore") !== false) {
            $chance = (int) ($chances["emerald"] ?? 10);
        } elseif (stripos($name, "Diamond Ore") !== false) {
            $chance = (int) ($chances["diamond"] ?? 8);
        } elseif (stripos($name, "Nether Gold Ore") !== false) {
            $chance = (int) ($chances["nether-gold"] ?? 5);
        } elseif (stripos($name, "Gold Ore") !== false) {
            $chance = (int) ($chances["gold"] ?? 4);
        } elseif (stripos($name, "Redstone Ore") !== false) {
            $chance = (int) ($chances["redstone"] ?? 3);
        } elseif (stripos($name, "Lapis Lazuli Ore") !== false) {
            $chance = (int) ($chances["lapis"] ?? 3);
        } elseif (stripos($name, "Iron Ore") !== false) {
            $chance = (int) ($chances["iron"] ?? 2);
        } elseif (stripos($name, "Copper Ore") !== false) {
            $chance = (int) ($chances["copper"] ?? 1);
        } elseif (stripos($name, "Coal Ore") !== false) {
            $chance = (int) ($chances["coal"] ?? 1);
        }
        if ($chance <= 0 || random_int(1, 100) > $chance) {
            return;
        }
        $this->lastMineHeart[$key] = time();
        $left = $p->getInventory()->addItem($this->makeHeartItem(1));
        foreach ($left as $dropItem) {
            $p->getWorld()->dropItem($p->getLocation()->add(0, 1, 0), $dropItem);
        }
        $p->sendMessage(self::msg("Mining se Custom Heart mila! " . TextFormat::GRAY . "(" . $name . ") Kha kar +1 heart permanent lo."));
    }

    public function onCommand(CommandSender $sender, Command $command, string $label, array $args): bool {
        switch (strtolower($command->getName())) {
            case "hearts":
                if ($sender instanceof Player) {
                    $h = $this->getHearts($sender);
                    $sender->sendMessage(self::msg("Tumhare hearts: " . TextFormat::RED . $h . TextFormat::WHITE . "/" . $this->cfgInt("max-hearts", 20) . " (" . ($h * 2) . " HP)"));
                } else {
                    $sender->sendMessage("Sirf player use kar sakta hai.");
                }
                return true;
            case "heartinfo":
                if (!isset($args[0])) {
                    $sender->sendMessage("Usage: /heartinfo <player>");
                    return true;
                }
                $t = $this->getServer()->getPlayerExact($args[0]);
                if ($t === null) {
                    // offline player ka stored data
                    $found = null;
                    foreach ($this->store->getAll() as $k => $v) {
                        $found = (int) $v;
                        break;
                    }
                    $sender->sendMessage($args[0] . " online nahi hai. (Hearts sirf online player ke liye dikhte hain, data players.yml me safe hai)");
                    return true;
                }
                $sender->sendMessage(self::msg($t->getName() . " ke hearts: " . $this->getHearts($t)));
                return true;
            case "giveheart":
                if (!isset($args[0])) {
                    $sender->sendMessage("Usage: /giveheart <player> [amount]");
                    return true;
                }
                $t = $this->getServer()->getPlayerExact($args[0]);
                if ($t === null) {
                    $sender->sendMessage("Player online nahi hai.");
                    return true;
                }
                $amt = isset($args[1]) ? max(1, min(64, (int) $args[1])) : 1;
                $t->getInventory()->addItem($this->makeHeartItem($amt));
                $sender->sendMessage(self::msg($t->getName() . " ko " . $amt . "x Heart item diya."));
                $t->sendMessage(self::msg("Tumhe " . $amt . "x Custom Heart mila hai!"));
                return true;
            case "sethearts":
                if (!isset($args[0]) || !isset($args[1])) {
                    $sender->sendMessage("Usage: /sethearts <player> <hearts>");
                    return true;
                }
                $t = $this->getServer()->getPlayerExact($args[0]);
                if ($t === null) {
                    $sender->sendMessage("Player online nahi hai.");
                    return true;
                }
                $this->setHearts($t, (int) $args[1], true);
                $sender->sendMessage(self::msg($t->getName() . " ke hearts set: " . $this->getHearts($t)));
                return true;
            case "lshelp":
                $lines = [
                    self::msg("=== Lifesteal Help ==="),
                    TextFormat::WHITE . "New player: 10 hearts + 1 welcome Custom Heart (khao = 11 hearts)",
                    TextFormat::WHITE . "Player kill: killer +1 heart, victim -1 heart",
                    TextFormat::WHITE . "Normal death: -1 heart, death spot par heart item drop",
                    TextFormat::WHITE . "Mining: Diamond/Emerald/Gold/Iron aadi ores se heart mil sakta hai",
                    TextFormat::WHITE . "Max: " . $this->cfgInt("max-hearts", 20) . " hearts | Min: " . $this->cfgInt("min-hearts", 1) . " heart",
                    TextFormat::WHITE . "Apne hearts: /hearts",
                ];
                foreach ($lines as $l) {
                    $sender->sendMessage($l);
                }
                return true;
        }
        return false;
    }
}
