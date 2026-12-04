# MikroTik CHR Bootstrap Config for Interop Lab
# Auto-applied on first boot

# System
/system identity set name=mikrotik-bng-lab
/system clock set time-zone-name=Asia/Dhaka

# Interface - WAN (connected to freeradius)
/interface ethernet set [ find default-name=ether1 ] name=wan
/ip address add address=172.20.20.10/24 interface=wan

# Interface - LAN (connected to test-runner)
/interface ethernet set [ find default-name=ether2 ] name=lan
/ip address add address=10.10.10.1/24 interface=lan

# RADIUS Client
/radius add service=ppp,login address=172.20.20.2 secret=testsecret authentication-port=1812 accounting-port=1813 timeout=3s src-address=172.20.20.10
/radius incoming set accept=yes port=3799

# PPP Profile
/ppp profile add name=default_10M rate-limit=10M/10M local-address=10.10.10.1 remote-address=pppoe_pool use-mpls=no use-compression=default use-encryption=default only-one=default change-tcp-mss=default

# IP Pool
/ip pool add name=pppoe_pool ranges=100.64.1.10-100.64.1.254

# PPPoE Server
/interface pppoe-server server add service-name=isp_lab interface=lan default-profile=default_10M authentication=mschap2,chap,pap keepalive-timeout=60 max-mru=1480 max-mtu=1480 mrru=disabled one-session-per-host=yes

# PPP AAA
/ppp aaa set use-radius=yes accounting=yes interim-update=5m

# Firewall - Allow RADIUS/CoA
/ip firewall filter add chain=input action=accept protocol=udp dst-port=1812,1813,3799 src-address=172.20.20.2 comment="Allow FreeRADIUS"
/ip firewall filter add chain=input action=accept protocol=tcp dst-port=8728,8729 src-address=172.20.20.0/24 comment="Allow API Management"

# Management
/ip service set www disabled=yes
/ip service set ssh port=22
/ip service set api port=8728
/ip service set api-ssl port=8729

# NTP
/system ntp client set enabled=yes primary-ntp=172.20.20.2 secondary-ntp=172.20.20.2