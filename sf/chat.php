<?php

class Chat {

	public static function getChat($gid, $limit = 5){
		$chat = $GLOBALS['db']->query("SELECT players.name, guildchat.spec, guildchat.message, guildchat.time FROM guildchat LEFT JOIN players ON guildchat.playerID = players.ID 
					WHERE guildchat.guildID = $gid ORDER BY chattime DESC LIMIT $limit");
		return $chat->fetchAll(PDO::FETCH_ASSOC);
	}

	//returns chattime
	public static function chatInsert($message, $guild, $player, $rank = 0){
		$spec = $rank;
		$time = $GLOBALS["CURRTIME"];
		$x = $GLOBALS['db']->query("SELECT Count(*) AS c FROM guildchat WHERE guildID = $guild;");
		$x = $x->fetch(PDO::FETCH_ASSOC)['c'];
		if ($x < 1) {
			$chattime = $GLOBALS['db']->query("SELECT Max(chattime) AS chattimer FROM guildchat WHERE guildID = $guild;");
			$chattime = $chattime->fetch(PDO::FETCH_ASSOC);
			$ctimer = (isset($chattime['chattimer']) && is_numeric($chattime['chattimer'])) ? (int) $chattime['chattimer'] + 1 : 1; // ★ 2026-12: '' (NULL_TO_STRING) no longer crashes
			
			$qry = $GLOBALS["db"]->prepare("INSERT INTO guildchat(guildID, playerID, message, time, chattime, spec) VALUES($guild, $player, :message, $time, $ctimer + 1, $spec)");
			
			$qry->bindParam(":message", $message);
			
			$qry->execute();
			
			// ★ 2026-12: removed `$GLOBALS['db']->exec();` (no argument → fatal error).
		}else{
			$chattime = $GLOBALS["db"]->prepare("SELECT @cht := Max(chattime) AS chattimer FROM guildchat WHERE guildID = $guild;
				INSERT INTO guildchat(guildID, playerID, message, time, chattime, spec) VALUES($guild, $player, :message, $time, @cht + 1, $spec)");
			
			$chattime->bindParam(":message", $message);
			
			$chattime->execute();
			
			$ctimer = (int) ($chattime->fetch(PDO::FETCH_ASSOC)['chattimer'] ?? 0) + 1;
		}
		return $ctimer;
	}

	public static function formatChat($messages){

		//gold donate
		//#dg#14:29 Pan Marcel#38500


		$chatHistory = ['', '', '', '', ''];

		$i = 0;
		foreach($messages as $msg){


			if(strpos($msg['message'], '#') !== false){
				//system message, formatted beforehand
				$chatHistory[$i] = $msg['message'];

			}else{
				//normal player message
				$message = $msg['message'];
				$formattedTime = gmdate("H:i", $msg['time'] + 7200);
				$name = $msg['name'];
				$perm = $msg['spec'];
				
				// TODO: languages
				if ($perm == '2') {
					$name = '[+]' . $name;
				}elseif ($perm == '3') {
					$name = '[++]' . $name;
				}elseif ($perm == '4') {
					$name = '@' . $name;
				}

				$chatHistory[$i]= "$formattedTime $name:§ $message"; 
			}
			$i++;
		}

		return join('/', $chatHistory);
	}

	//checks if chat message is a system message
	public static function containsSystemMessage($chat){

		//fix this shit

		foreach($chat as $msg)
			if(strpos($msg['message'], '#') !== false)
				return true;
		

		return false;
	}

	public static function formatMessages($messages){
		// Client erwartet EXAKT: ID,Name,HasRead,Topic,Time
		$msgs = [];

		foreach ($messages as $m) {
			$id      = (int)($m['ID'] ?? 0);
			$name    = (string)($m['name'] ?? '');
			$hasRead = !empty($m['hasRead']) ? 1 : 0;
			$topic   = (string)($m['topic'] ?? '');
			$time    = (int)($m['time'] ?? 0);

			// Wichtig: KEIN admin_news hier setzen!
			// admin_news kommt NUR über die News-UNION in req.php
			if ($name === '') $name = 'admin';

			// minimal säubern
			$name  = str_replace([';', "\r", "\n"], [' ', ' ', ' '], $name);
			$topic = str_replace([';', "\r", "\n"], [' ', ' ', ' '], $topic);

			$msgs[] = $id . ',' . $name . ',' . $hasRead . ',' . $topic . ',' . $time;
		}

		return join(';', $msgs);
	}


	
	public static function formatWhispers($data) {
		if ($data == '')
			return '';
		// 19:37 Brayght:§ Szia
		$whispers = [];
		$data = explode('/', $data);
		krsort($data);
		foreach($data as $in) {
			$array = explode(':', $in); // 0 name, 1 time, 2 msg
			
			$whispers[] = date('H:i', $array[1]) . ' ' . $array[0] . ':§ ' . $array[2];
		}
		
		return implode('/', $whispers);
	}

}

?>