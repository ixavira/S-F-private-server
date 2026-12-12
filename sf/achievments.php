<?php
// Achievments by Greg
/*
	- List (Hungarian) -
	038 - A boldog 18-as
	001 - Világjáró
	017 - Sárkánylovas
	042 - Naturista
	012 - Lehúzók lehúzója
*/
class Achievments{
	public $data = [];
	function __construct($data){
		if($data === "1") {
            // "1" means all completed in legacy format. 
            // We fill 208 items with "y" (completed).
            $this->data = array_fill(0, 208, "y");
        } else {
			$this->data = explode("/", $data);
        }
        
        // Ensure we have 208 items
        if(count($this->data) < 208) {
            $this->generate();
        }
	}

	public function complete(){
        // Check if all items are "y"
        foreach($this->data as $val) {
            if($val !== "y") return false;
        }
		return true;
	}

	public function required($key){
		return -1;
	}

	public function generate(){
        $oldData = $this->data;
		for($i = 0; $i < 208; $i++){
            if (isset($oldData[$i])) {
                $this->data[$i] = $oldData[$i];
            } else {
                $req = $this->required($i);
                if($req < 0)
                    $this->data[$i] = "n";
                else
                    $this->data[$i] = $req;
            }
		}
	}

	public function save($key, $val){
        // Ensure data is array
        if(!is_array($this->data)) $this->data = [];
        
		if($val === true)
			$this->data[$key] = "y";
		else{
			if($this->required($key) >= $val)
				$this->data[$key] = "y";
			else
				$this->data[$key] = $val;
		}
		return implode("/", $this->data);
	}

	public function getText(){
		$achi = [];
		for($i = 0; $i < 208; $i++){
			$temp = isset($this->data[$i]) ? $this->data[$i] : "n";
			// "y" = completed, "-2" = pending animation (treat as completed for display)
			if($temp == "y" || $temp == "-2")
				$achi[$i] = 1;
			else if(is_numeric($temp) && intval($temp) > 0)
				$achi[$i] = intval($temp);
			else
				$achi[$i] = 0;
		}
		// DEBUG LOGGING
		error_log("ACHIEVEMENT DEBUG: getText returning " . count($achi) . " items. Data count: " . count($this->data));
		return $achi;
	}
}