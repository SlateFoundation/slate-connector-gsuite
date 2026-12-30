<?php

// handlers run in order of their names, so this comes before gsuite-sign-out:
// someone who knows the old password cannot sign in again in between
return Slate\Connectors\GSuite\Connector::onAccountLockedSetPassword($_EVENT['Person']);
