<?php

// does nothing unless Slate\Connectors\GSuite\Connector::$pushPasswords is on
$previousOnPasswordSet = Emergence\People\User::$onPasswordSet;

Emergence\People\User::$onPasswordSet = function (
    #[\SensitiveParameter]
    $password,
    $User
) use ($previousOnPasswordSet) {
    if (is_callable($previousOnPasswordSet)) {
        $previousOnPasswordSet($password, $User);
    }

    Slate\Connectors\GSuite\Connector::onPasswordSet($password, $User);
};
