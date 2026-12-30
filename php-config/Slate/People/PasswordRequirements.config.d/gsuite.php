<?php

// asked whenever a password is set, because $pushPasswords may be configured
// after this file has run
Slate\People\PasswordRequirements::$sources['gsuite'] = function () {
    return Slate\Connectors\GSuite\Connector::getPasswordRequirements();
};
