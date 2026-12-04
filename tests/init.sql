CREATE DATABASE glpi10;
CREATE DATABASE glpi11;
CREATE DATABASE glpi12;
CREATE USER 'validation'@'%' IDENTIFIED BY 'disposable-validation-only';
GRANT ALL ON glpi10.* TO 'validation'@'%';
GRANT ALL ON glpi11.* TO 'validation'@'%';
GRANT ALL ON glpi12.* TO 'validation'@'%';
