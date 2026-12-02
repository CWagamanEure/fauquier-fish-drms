-- Import rows set aside with Skip wait in Needs review ('review') until someone fixes or discards them.
ALTER TABLE import_rows MODIFY status ENUM('ready','saving','error','duplicate','imported','skipped','review') NOT NULL;
