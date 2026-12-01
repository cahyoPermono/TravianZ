<tbody>
		<tr>
			<th><?php echo TZ_OTHER; ?></th>

		</tr>
		<tr>
			<td class="details">
				<table cellpadding="1" cellspacing="1">
					<tr>
					    <td class="ico"><img src="img/x.gif" class="unit uhab" alt="<?php echo POP; ?>" title="<?php echo POP; ?>" /></td>
					    <td class="desc"><?php echo POP; ?></td>
					    <td class="value"><input class="text" type="text" name="ew2" value="<?php echo $form->getValue('ew2')==""? 1 : $form->getValue('ew2'); ?>" maxlength="4" title="<?php echo TZ_NUMBER; ?> <?php echo POP; ?>" /></td>

					    <td class="research"></td>
				    </tr>
					<tr>
					    <td class="ico"><img src="img/x.gif" class="unit upal" alt="<?php echo TZ_STONEMASON_S_LODGE; ?>" title="<?php echo TZ_STONEMASON_S_LODGE; ?>" /></td>
					    <td class="desc" title="<?php echo TZ_STONEMASON_S_LODGE; ?>"><?php echo TZ_STONEMASON_S_LODGE; ?></td>
					    <td class="value"><input class="text" type="text" name="stonemason" value="<?php echo $form->getValue('stonemason')==""? 0 : $form->getValue('stonemason'); ?>" maxlength="2" title="<?php echo LEVEL; ?> <?php echo TZ_STONEMASON_S_LODGE; ?>" /></td>
					    <td class="research"></td>
				    </tr>
                    <?php
                    $wallDefs = [
                        1  => ['uwall',  'City Wall'],
                        2  => ['ubarr',  'Earth Wall'],
                        3  => ['ustock', 'Palisade'],
                        6  => ['uwall',  'Makeshift Wall'],
                        7  => ['uwall',  'Stone Wall'],
                        8  => ['uwall',  'Defensive Wall'],
                        9  => ['uwall',  'Barricade'],
                        10 => ['ubarr',  'Benteng Kedaton'],
                    ];
                    foreach ($wallDefs as $wTribe => [$wClass, $wLabel]) {
                        if (!in_array($wTribe, $target)) {
                            continue;
                        }
                        $wKey = 'wall' . $wTribe;
                        $wVal = isset($_POST[$wKey]) ? (int)$_POST[$wKey] : (int)$form->getValue($wKey);
                        echo "<tr>
\t\t\t\t\t\t    <td class=\"ico\"><img src=\"img/x.gif\" class=\"unit {$wClass}\" alt=\"{$wLabel}\" title=\"{$wLabel}\" /></td>
\t\t\t\t\t\t    <td class=\"desc\">{$wLabel}</td>
\t\t\t\t\t\t    <td class=\"value\"><input class=\"text\" type=\"text\" name=\"{$wKey}\" value=\"{$wVal}\" maxlength=\"2\" title=\"level {$wLabel}\" /></td>
\t\t\t\t\t\t    <td class=\"research\"></td>
\t\t\t\t    \t</tr>";
                    }
                    ?>
                        <tr>
					    <td class="ico"><img src="img/x.gif" class="unit upal" alt="<?php echo PALACE; ?>" title="<?php echo PALACE; ?>" /></td>
					    <td class="desc" title="<?php echo TZ_PALACE_RESIDENCE; ?>"><?php echo PALACE; ?></td>
					    <td class="value"><input class="text" type="text" name="palast" value="<?php echo $form->getValue('palast')==""? 0 : $form->getValue('palast'); ?>" maxlength="2" title="<?php echo LEVEL; ?> <?php echo PALACE; ?>" /></td>
					    <td class="research"></td>
				    </tr>
				    <tr>
						<td class="ico"><img src="img/x.gif" class="unit uhero" title="<?php echo U0; ?>" alt="<?php echo U0; ?>" /></td>
						<td class="desc"><?php echo TZ_HERO_DEF_BONUS; ?></td>
						<td class="value"><input class="text" type="text" name="h_def_bonus" value="<?php echo $form->getValue('h_def_bonus')==""? 0 : $form->getValue('h_def_bonus'); ?>" maxlength="4" title="<?php echo TZ_HERO_DEF_BONUS; ?>" /></td>
						<td class="research"></td>
				    </tr>
					
					
				</table>
			</td>
		</tr></tbody></table>
