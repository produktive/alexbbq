CC=gcc
CFLAGS=-Wall -Wextra -O2
GPIO_BACKEND ?= gpiod
ifeq ($(GPIO_BACKEND),gpiod)
CFLAGS += -DUSE_GPIOD
LDLIBS = -lgpiod -lsqlite3
else ifeq ($(GPIO_BACKEND),pigpio)
LDLIBS = -lpigpio -lrt -lpthread -lsqlite3
else
$(error Unsupported GPIO_BACKEND)
endif

maverick: maverick.c
	$(CC) $(CFLAGS) -o maverick maverick.c $(LDFLAGS) $(LDLIBS)

clean:
	rm -f maverick
